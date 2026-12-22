<?php

namespace App\Domains\Repository\Services\GitProviders;

use App\Domains\Repository\Contracts\Data\CommitData;
use App\Domains\Repository\Contracts\Data\RefData;
use App\Domains\Repository\Contracts\Data\RepositorySuggestionData;
use App\Domains\Repository\Exceptions\GitProviderException;
use App\Domains\Repository\Exceptions\GitProviderRateLimitedException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class BitbucketProvider extends AbstractGitProvider
{
    protected function configureHttpClient(): PendingRequest
    {
        $email = $this->getCredential('email', '');
        $apiToken = $this->getCredential('api_token', '');

        return $this->withRetries(Http::baseUrl('https://api.bitbucket.org/2.0')
            ->withBasicAuth($email, $apiToken)
            ->withHeaders([
                'Accept' => 'application/json',
            ])
            ->timeout(30));
    }

    /**
     * @return array<int, array{name: string, commit: string}>
     */
    public function getTags(): array
    {
        try {
            $tags = [];
            $url = "/repositories/{$this->repositoryIdentifier}/refs/tags";
            $params = ['pagelen' => 100];

            do {
                $response = $params === []
                    ? $this->http->get($url)
                    : $this->http->get($url, $params);

                if ($response->failed()) {
                    throw new GitProviderException(
                        "Failed to fetch tags from Bitbucket: {$response->body()}"
                    );
                }

                $data = $response->json();

                foreach ($data['values'] ?? [] as $tag) {
                    $tags[] = [
                        'name' => $tag['name'],
                        'commit' => $tag['target']['hash'],
                    ];
                }

                $url = $this->extractNextPath($data['next'] ?? null);
                $params = [];
            } while ($url !== null);

            return $tags;
        } catch (\Exception $e) {
            Log::error('Bitbucket API error fetching tags', [
                'repository' => $this->repositoryIdentifier,
                'error' => $e->getMessage(),
            ]);

            throw new GitProviderException(
                "Failed to fetch tags: {$e->getMessage()}",
                previous: $e
            );
        }
    }

    /**
     * @return array<int, array{name: string, commit: string}>
     */
    public function getBranches(): array
    {
        try {
            $branches = [];
            $url = "/repositories/{$this->repositoryIdentifier}/refs/branches";
            $params = ['pagelen' => 100];

            do {
                $response = $params === []
                    ? $this->http->get($url)
                    : $this->http->get($url, $params);

                if ($response->failed()) {
                    throw new GitProviderException(
                        "Failed to fetch branches from Bitbucket: {$response->body()}"
                    );
                }

                $data = $response->json();

                foreach ($data['values'] ?? [] as $branch) {
                    $branches[] = [
                        'name' => $branch['name'],
                        'commit' => $branch['target']['hash'],
                    ];
                }

                $url = $this->extractNextPath($data['next'] ?? null);
                $params = [];
            } while ($url !== null);

            return $branches;
        } catch (\Exception $e) {
            Log::error('Bitbucket API error fetching branches', [
                'repository' => $this->repositoryIdentifier,
                'error' => $e->getMessage(),
            ]);

            throw new GitProviderException(
                "Failed to fetch branches: {$e->getMessage()}",
                previous: $e
            );
        }
    }

    public function getFileContent(string $ref, string $path): ?string
    {
        try {
            // accept() changes the client in place; later JSON calls must keep their header
            $response = (clone $this->http)
                ->accept('application/octet-stream')
                ->get("/repositories/{$this->repositoryIdentifier}/src/{$ref}/{$path}");

            if ($response->status() === 404) {
                return null;
            }

            if ($response->failed()) {
                throw new GitProviderException(
                    "Failed to fetch file from Bitbucket: {$response->body()}"
                );
            }

            return $response->body();
        } catch (\Exception $e) {
            Log::error('Bitbucket API error fetching file content', [
                'repository' => $this->repositoryIdentifier,
                'ref' => $ref,
                'path' => $path,
                'error' => $e->getMessage(),
            ]);

            throw new GitProviderException(
                "Failed to fetch file content: {$e->getMessage()}",
                previous: $e
            );
        }
    }

    /**
     * @return array<int, array{name: string, type: 'dir'|'file'}>
     */
    public function listDirectory(string $ref, string $path): array
    {
        try {
            $entries = [];
            $path = trim($path, '/');
            $url = "/repositories/{$this->repositoryIdentifier}/src/{$ref}/".($path === '' ? '' : "{$path}/");
            $params = ['pagelen' => 100];

            do {
                $response = $params === []
                    ? $this->http->get($url)
                    : $this->http->get($url, $params);

                if ($response->status() === 404) {
                    return [];
                }

                if ($response->failed()) {
                    throw new GitProviderException(
                        "Failed to list directory on Bitbucket: {$response->body()}"
                    );
                }

                $data = $response->json();

                // A file path returns the raw file rather than a listing
                if (! is_array($data) || ! is_array($data['values'] ?? null)) {
                    return [];
                }

                foreach ($data['values'] as $entry) {
                    $entries[] = [
                        'name' => basename((string) $entry['path']),
                        'type' => ($entry['type'] ?? null) === 'commit_directory' ? 'dir' : 'file',
                    ];
                }

                $url = $this->extractNextPath($data['next'] ?? null);
                $params = [];
            } while ($url !== null);

            return $entries;
        } catch (GitProviderException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Bitbucket API error listing directory', [
                'repository' => $this->repositoryIdentifier,
                'ref' => $ref,
                'path' => $path,
                'error' => $e->getMessage(),
            ]);

            throw new GitProviderException(
                "Failed to list directory: {$e->getMessage()}",
                previous: $e
            );
        }
    }

    public function resolveBranch(?string $branch = null): RefData
    {
        $repository = "/repositories/{$this->repositoryIdentifier}";
        $branch ??= $this->getJson($repository, [], 'read the repository')->json('mainbranch.name');
        $response = $this->getJson("{$repository}/refs/branches/".implode('/', array_map(rawurlencode(...), explode('/', (string) $branch))), [], "find the branch {$branch}");

        return $this->branchRef($branch, $response->json('target.hash'));
    }

    /**
     * @return array<int, string>
     */
    public function findFiles(string $commit, string $name): array
    {
        $paths = [];
        $url = "/repositories/{$this->repositoryIdentifier}/src/{$commit}/";
        $query = ['pagelen' => 100, 'max_depth' => 10, 'q' => "path ~ \"{$name}\""];

        while ($url !== null) {
            $response = $this->getJson($url, $query, 'list the files');

            foreach ((array) $response->json('values') as $entry) {
                if ($entry['type'] === 'commit_file' && basename($entry['path']) === $name) {
                    $paths[] = $entry['path'];
                }
            }

            $url = $this->extractNextPath($response->json('next'));
            $query = [];
        }

        return $paths;
    }

    public function getLastCommit(string $commit, string $path): ?CommitData
    {
        $response = $this->getJson(
            "/repositories/{$this->repositoryIdentifier}/commits/{$commit}",
            ['path' => $path, 'pagelen' => 1],
            'read the history',
        );

        return $this->commitData($response->json('values.0.hash'), $response->json('values.0.date'));
    }

    public function ensureRepositoryAccess(): void
    {
        $this->ensureApiAccess("/repositories/{$this->repositoryIdentifier}", $this->accessFailureMessage(...));
    }

    public function ensureRefResolves(string $ref): void
    {
        $this->ensureApiAccess("/repositories/{$this->repositoryIdentifier}/commit/{$ref}", $this->accessFailureMessage(...));
    }

    protected function accessFailureMessage(?int $status): string
    {
        $repository = $this->repositoryIdentifier;

        if ($status === null) {
            return 'Could not connect to Bitbucket. Try again later, and check that Bitbucket is reachable from Pricore if this persists.';
        }

        if (! $this->hasCredential('api_token')) {
            return 'No Bitbucket API token is available for this repository. '.static::CREDENTIALS_HINT;
        }

        return match ($status) {
            401 => 'Bitbucket rejected the email and API token (HTTP 401). The token may have expired or been revoked. '.static::CREDENTIALS_HINT,
            403 => "Bitbucket denied access to {$repository} (HTTP 403). The API token needs the read:repository:bitbucket scope. ".static::CREDENTIALS_HINT,
            404 => "Bitbucket could not find {$repository} (HTTP 404). Check the workspace and repository name, and that the account has access to it. ".static::CREDENTIALS_HINT,
            default => "Bitbucket responded with HTTP {$status} for {$repository}. Try again later.",
        };
    }

    public function getRepositoryUrl(): string
    {
        // Bitbucket Cloud serves SSH only on ssh.bitbucket.org; bitbucket.org is HTTPS-only.
        return "git@ssh.bitbucket.org:{$this->repositoryIdentifier}.git";
    }

    /**
     * @return array{id: string, active: bool}
     */
    public function createWebhook(string $url, string $secret): array
    {
        try {
            $response = $this->http->post("/repositories/{$this->repositoryIdentifier}/hooks", [
                'description' => 'Pricore',
                'url' => $url,
                'active' => true,
                'events' => ['repo:push'],
                'secret' => $secret,
            ]);

            if ($response->failed()) {
                throw new GitProviderException(
                    "Failed to create webhook at Bitbucket: {$response->body()}"
                );
            }

            $data = $response->json();

            return [
                'id' => $data['uuid'],
                'active' => $data['active'] ?? true,
            ];
        } catch (GitProviderException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Bitbucket API error creating webhook', [
                'repository' => $this->repositoryIdentifier,
                'error' => $e->getMessage(),
            ]);

            throw new GitProviderException(
                "Failed to create webhook: {$e->getMessage()}",
                previous: $e
            );
        }
    }

    public function deleteWebhook(int|string $hookId): void
    {
        try {
            $response = $this->http->delete("/repositories/{$this->repositoryIdentifier}/hooks/{$hookId}");

            if ($response->status() !== 404 && $response->failed()) {
                throw new GitProviderException(
                    "Failed to delete webhook at Bitbucket: {$response->body()}"
                );
            }
        } catch (GitProviderException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Bitbucket API error deleting webhook', [
                'repository' => $this->repositoryIdentifier,
                'hookId' => $hookId,
                'error' => $e->getMessage(),
            ]);

            throw new GitProviderException(
                "Failed to delete webhook: {$e->getMessage()}",
                previous: $e
            );
        }
    }

    protected function downloadFullArchive(string $ref, string $outputPath): bool
    {
        try {
            $email = $this->getCredential('email', '');
            $apiToken = $this->getCredential('api_token', '');

            $response = $this->withRetries(Http::withBasicAuth($email, $apiToken))
                ->timeout(60)
                ->withOptions(['sink' => $outputPath])
                ->get("https://bitbucket.org/{$this->repositoryIdentifier}/get/{$ref}.zip");

            return $response->successful() && file_exists($outputPath);
        } catch (GitProviderRateLimitedException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::warning('Bitbucket API error downloading archive', [
                'repository' => $this->repositoryIdentifier,
                'ref' => $ref,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Bitbucket Cloud sunset its cross-workspace enumeration APIs in
     * CHANGE-2770 (2026-04-14): /workspaces, /repositories?role=member, and
     * related endpoints all return a deprecation error. There is no
     * replacement for listing the workspaces an authenticated user belongs to,
     * so the UI must collect the workspace slug from the user instead.
     *
     * @return array<int, string>
     */
    public function getOwners(): array
    {
        return [];
    }

    /**
     * @return array<int, RepositorySuggestionData>
     */
    public function getRepositories(?string $owner = null): array
    {
        if ($owner === null || $owner === '') {
            throw new GitProviderException(
                'Bitbucket requires a workspace to list repositories. Cross-workspace listing was sunset by Atlassian on 2026-04-14.'
            );
        }

        try {
            $repositories = [];
            $url = "/repositories/{$owner}";
            $params = ['pagelen' => 100];

            do {
                $response = $params === []
                    ? $this->http->get($url)
                    : $this->http->get($url, $params);
                $this->throwIfResponseUnauthorized($response);

                if ($response->failed()) {
                    throw new GitProviderException(
                        "Failed to fetch repositories from Bitbucket: {$response->body()}"
                    );
                }

                $data = $response->json();

                foreach ($data['values'] ?? [] as $repo) {
                    $repositories[] = RepositorySuggestionData::fromBitbucketArray($repo);
                }

                $url = $this->extractNextPath($data['next'] ?? null);
                $params = [];
            } while ($url !== null);

            return $repositories;
        } catch (\Exception $e) {
            Log::error('Bitbucket API error fetching repositories', [
                'error' => $e->getMessage(),
            ]);

            throw new GitProviderException(
                "Failed to fetch repositories: {$e->getMessage()}",
                previous: $e
            );
        }
    }

    /**
     * Throw a user-friendly error if the response indicates auth/scope failure.
     */
    protected function throwIfResponseUnauthorized(Response $response): void
    {
        if ($response->status() === 401) {
            throw new GitProviderException(
                'Invalid Bitbucket credentials. Please check your email and API token in Settings → Git Providers.'
            );
        }

        if ($response->status() === 403) {
            $detail = $response->json('error.detail.required', []);
            $scopes = $detail ? ' Required scopes: '.implode(', ', $detail).'.' : '';

            throw new GitProviderException(
                'Your Bitbucket API token is missing required scopes.'.$scopes
            );
        }
    }

    /**
     * Extract the relative path from a Bitbucket absolute next URL.
     */
    protected function extractNextPath(?string $nextUrl): ?string
    {
        if ($nextUrl === null) {
            return null;
        }

        $parsed = parse_url($nextUrl);
        if ($parsed === false || ! isset($parsed['path'])) {
            return null;
        }

        $path = $parsed['path'];

        // Remove the /2.0 prefix since the HTTP client already has it as base URL
        if (str_starts_with($path, '/2.0')) {
            $path = substr($path, 4);
        }

        if (isset($parsed['query'])) {
            $path .= '?'.$parsed['query'];
        }

        return $path;
    }
}
