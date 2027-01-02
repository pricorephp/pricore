<?php

namespace App\Domains\Repository\Services\GitProviders;

use App\Domains\Repository\Contracts\Data\CommitData;
use App\Domains\Repository\Contracts\Data\RefData;
use App\Domains\Repository\Contracts\Data\RepositorySuggestionData;
use App\Domains\Repository\Exceptions\GitProviderException;
use App\Domains\Repository\Exceptions\GitProviderRateLimitedException;
use App\Domains\Repository\Services\Http\GitLabUrlGuard;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GitLabProvider extends AbstractGitProvider
{
    protected function configureHttpClient(): PendingRequest
    {
        $token = $this->getCredential('token');
        $baseUrl = rtrim($this->getBaseUrl(), '/').'/api/v4';

        return $this->withRetries(Http::baseUrl($baseUrl)
            ->withToken($token ?? '')
            ->withMiddleware(app(GitLabUrlGuard::class)->middleware())
            ->timeout(30));
    }

    public function getBaseUrl(): string
    {
        return rtrim($this->getCredential('url', 'https://gitlab.com'), '/');
    }

    protected function getEncodedProjectPath(): string
    {
        return urlencode($this->repositoryIdentifier);
    }

    /**
     * @return array<int, array{name: string, commit: string}>
     */
    public function getTags(): array
    {
        try {
            $tags = [];
            $page = 1;
            $perPage = 100;
            $projectPath = $this->getEncodedProjectPath();

            do {
                $response = $this->http->get("/projects/{$projectPath}/repository/tags", [
                    'per_page' => $perPage,
                    'page' => $page,
                ]);

                if ($response->failed()) {
                    throw new GitProviderException(
                        "Failed to fetch tags from GitLab: {$response->body()}"
                    );
                }

                $pageTags = $response->json();

                foreach ($pageTags as $tag) {
                    $tags[] = [
                        'name' => $tag['name'],
                        'commit' => $tag['commit']['id'],
                    ];
                }

                $page++;
            } while (count($pageTags) === $perPage);

            return $tags;
        } catch (\Exception $e) {
            Log::error('GitLab API error fetching tags', [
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
            $page = 1;
            $perPage = 100;
            $projectPath = $this->getEncodedProjectPath();

            do {
                $response = $this->http->get("/projects/{$projectPath}/repository/branches", [
                    'per_page' => $perPage,
                    'page' => $page,
                ]);

                if ($response->failed()) {
                    throw new GitProviderException(
                        "Failed to fetch branches from GitLab: {$response->body()}"
                    );
                }

                $pageBranches = $response->json();

                foreach ($pageBranches as $branch) {
                    $branches[] = [
                        'name' => $branch['name'],
                        'commit' => $branch['commit']['id'],
                    ];
                }

                $page++;
            } while (count($pageBranches) === $perPage);

            return $branches;
        } catch (\Exception $e) {
            Log::error('GitLab API error fetching branches', [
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
            $projectPath = $this->getEncodedProjectPath();
            $encodedPath = urlencode($path);

            $response = $this->http->get("/projects/{$projectPath}/repository/files/{$encodedPath}", [
                'ref' => $ref,
            ]);

            if ($response->status() === 404) {
                return null;
            }

            if ($response->failed()) {
                throw new GitProviderException(
                    "Failed to fetch file from GitLab: {$response->body()}"
                );
            }

            $data = $response->json();

            if (isset($data['content']) && ($data['encoding'] ?? '') === 'base64') {
                return base64_decode($data['content']);
            }

            return $data['content'] ?? null;
        } catch (\Exception $e) {
            Log::error('GitLab API error fetching file content', [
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
            $page = 1;
            $perPage = 100;
            $projectPath = $this->getEncodedProjectPath();
            $path = trim($path, '/');

            do {
                $params = ['ref' => $ref, 'per_page' => $perPage, 'page' => $page];

                if ($path !== '') {
                    $params['path'] = $path;
                }

                $response = $this->http->get("/projects/{$projectPath}/repository/tree", $params);

                if ($response->status() === 404) {
                    return [];
                }

                if ($response->failed()) {
                    throw new GitProviderException(
                        "Failed to list directory on GitLab: {$response->body()}"
                    );
                }

                $pageEntries = $response->json();

                if (! is_array($pageEntries)) {
                    return [];
                }

                foreach ($pageEntries as $entry) {
                    $entries[] = [
                        'name' => (string) $entry['name'],
                        'type' => ($entry['type'] ?? null) === 'tree' ? 'dir' : 'file',
                    ];
                }

                $page++;
            } while (count($pageEntries) === $perPage);

            return $entries;
        } catch (GitProviderException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('GitLab API error listing directory', [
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
        $project = "/projects/{$this->getEncodedProjectPath()}";
        $branch ??= $this->getJson($project, [], 'read the repository')->json('default_branch');
        $response = $this->getJson("{$project}/repository/branches/".rawurlencode((string) $branch), [], "find the branch {$branch}");

        return $this->branchRef($branch, $response->json('commit.id'));
    }

    /**
     * GitLab lists at most 100 files per request, so stop at 10,000.
     *
     * @return array<int, string>
     */
    public function findFiles(string $commit, string $name): array
    {
        $paths = [];

        for ($page = 1; $page <= 100; $page++) {
            $entries = (array) $this->getJson(
                "/projects/{$this->getEncodedProjectPath()}/repository/tree",
                ['ref' => $commit, 'recursive' => 'true', 'per_page' => 100, 'page' => $page],
                'list the files',
            )->json();

            foreach ($entries as $entry) {
                if ($entry['type'] === 'blob' && $entry['name'] === $name) {
                    $paths[] = $entry['path'];
                }
            }

            if (count($entries) < 100) {
                break;
            }
        }

        return $paths;
    }

    public function getLastCommit(string $commit, string $path): ?CommitData
    {
        $response = $this->getJson(
            "/projects/{$this->getEncodedProjectPath()}/repository/commits",
            ['ref_name' => $commit, 'path' => $path, 'per_page' => 1],
            'read the history',
        );

        return $this->commitData($response->json('0.id'), $response->json('0.committed_date'));
    }

    public function ensureRepositoryAccess(): void
    {
        $this->ensureApiAccess("/projects/{$this->getEncodedProjectPath()}", $this->accessFailureMessage(...));
    }

    public function ensureRefResolves(string $ref): void
    {
        $this->ensureApiAccess("/projects/{$this->getEncodedProjectPath()}/repository/commits/".urlencode($ref), $this->accessFailureMessage(...));
    }

    protected function accessFailureMessage(?int $status): string
    {
        $gitLab = "GitLab at {$this->getBaseUrl()}";
        $project = $this->repositoryIdentifier;

        if ($status === null) {
            return "Could not connect to {$gitLab}. Check the GitLab URL under Settings > Git Providers, and that the instance is reachable from Pricore and uses a trusted TLS certificate.";
        }

        if (! $this->hasCredential('token')) {
            return 'No GitLab token is available for this repository. '.static::CREDENTIALS_HINT;
        }

        // Without a URL the request went to GitLab.com, whatever the token was made for
        $selfHostedHint = $this->hasCredential('url')
            ? ''
            : ' For a self-hosted instance, also set the GitLab URL in the credentials.';

        return match ($status) {
            401 => "{$gitLab} rejected the token (HTTP 401). It may have expired or been revoked, or belong to another GitLab instance. ".static::CREDENTIALS_HINT.$selfHostedHint,
            403 => "{$gitLab} denied access to project {$project} (HTTP 403). The token needs the api scope, and an IP allowlist or firewall on the instance can also block Pricore. ".static::CREDENTIALS_HINT,
            404 => "{$gitLab} could not find project {$project} (HTTP 404). Check the project path, and that the token's account has at least the Reporter role, since GitLab hides projects an account cannot access. ".static::CREDENTIALS_HINT.$selfHostedHint,
            default => "{$gitLab} responded with HTTP {$status} for project {$project}. Try again later, and check the instance if this persists.",
        };
    }

    public function getRepositoryUrl(): string
    {
        $baseUrl = $this->getBaseUrl();

        return "{$baseUrl}/{$this->repositoryIdentifier}.git";
    }

    protected function downloadFullArchive(string $ref, string $outputPath): bool
    {
        try {
            $projectPath = $this->getEncodedProjectPath();

            /** @var Response $response */
            // withOptions() changes the client in place; the sink must not outlive this request
            $response = (clone $this->http)
                ->withOptions(['sink' => $outputPath])
                ->get("/projects/{$projectPath}/repository/archive.zip", [
                    'sha' => $ref,
                ]);

            return $response->successful() && file_exists($outputPath);
        } catch (GitProviderRateLimitedException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::warning('GitLab API error downloading archive', [
                'repository' => $this->repositoryIdentifier,
                'ref' => $ref,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * @return array{id: int, active: bool}
     */
    public function createWebhook(string $url, string $secret): array
    {
        try {
            $projectPath = $this->getEncodedProjectPath();

            $response = $this->http->post("/projects/{$projectPath}/hooks", [
                'url' => $url,
                'push_events' => true,
                'tag_push_events' => true,
                'token' => $secret,
                'enable_ssl_verification' => true,
            ]);

            if ($response->failed()) {
                throw new GitProviderException(
                    "Failed to create webhook at GitLab: {$response->body()}"
                );
            }

            $data = $response->json();

            return [
                'id' => $data['id'],
                'active' => true,
            ];
        } catch (GitProviderException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('GitLab API error creating webhook', [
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
            $projectPath = $this->getEncodedProjectPath();

            $response = $this->http->delete("/projects/{$projectPath}/hooks/{$hookId}");

            if ($response->status() !== 404 && $response->failed()) {
                throw new GitProviderException(
                    "Failed to delete webhook at GitLab: {$response->body()}"
                );
            }
        } catch (GitProviderException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('GitLab API error deleting webhook', [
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

    /**
     * @return array<int, string>
     */
    public function getOwners(): array
    {
        try {
            $owners = [];

            $userResponse = $this->http->get('/user');
            if ($userResponse->successful()) {
                $owners[] = $userResponse->json('username');
            }

            $page = 1;
            do {
                $response = $this->http->get('/groups', [
                    'min_access_level' => 20,
                    'per_page' => 100,
                    'page' => $page,
                ]);

                if ($response->failed()) {
                    break;
                }

                $groups = $response->json();
                foreach ($groups as $group) {
                    $owners[] = $group['full_path'];
                }

                $page++;
            } while (count($groups) === 100);

            return $owners;
        } catch (\Exception $e) {
            Log::error('GitLab API error fetching owners', [
                'error' => $e->getMessage(),
            ]);

            throw new GitProviderException(
                "Failed to fetch owners: {$e->getMessage()}",
                previous: $e
            );
        }
    }

    /**
     * @return array<int, RepositorySuggestionData>
     */
    public function getRepositories(?string $owner = null): array
    {
        try {
            $repositories = [];
            $page = 1;
            $perPage = 100;

            do {
                $params = [
                    'membership' => true,
                    'min_access_level' => 20,
                    'per_page' => $perPage,
                    'page' => $page,
                    'order_by' => 'updated_at',
                    'sort' => 'desc',
                ];

                if ($owner) {
                    $params['search_namespaces'] = true;
                    $params['search'] = $owner.'/';
                }

                $response = $this->http->get('/projects', $params);

                if ($response->failed()) {
                    throw new GitProviderException(
                        "Failed to fetch repositories from GitLab: {$response->body()}"
                    );
                }

                $pageRepos = $response->json();

                foreach ($pageRepos as $repo) {
                    $suggestion = RepositorySuggestionData::fromGitLabArray($repo);
                    if ($owner && ! str_starts_with($suggestion->fullName, $owner.'/')) {
                        continue;
                    }
                    $repositories[] = $suggestion;
                }

                $page++;
            } while (count($pageRepos) === $perPage);

            return $repositories;
        } catch (\Exception $e) {
            Log::error('GitLab API error fetching repositories', [
                'error' => $e->getMessage(),
            ]);

            throw new GitProviderException(
                "Failed to fetch repositories: {$e->getMessage()}",
                previous: $e
            );
        }
    }
}
