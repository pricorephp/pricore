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
use Psr\Http\Message\ResponseInterface;

class GitHubProvider extends AbstractGitProvider
{
    protected function configureHttpClient(): PendingRequest
    {
        $token = $this->getCredential('token');

        return $this->withRetries(Http::baseUrl('https://api.github.com')
            ->withHeaders([
                'Accept' => 'application/vnd.github+json',
                'X-GitHub-Api-Version' => '2022-11-28',
            ])
            ->when($token, fn (PendingRequest $http) => $http->withToken($token))
            ->timeout(30))
            ->withResponseMiddleware(function (ResponseInterface $response) {
                $remaining = $response->getHeaderLine('X-RateLimit-Remaining');

                if ($remaining !== '' && (int) $remaining < 100) {
                    Log::warning('GitHub API rate limit running low', [
                        'repository' => $this->repositoryIdentifier,
                        'remaining' => $remaining,
                        'reset' => $response->getHeaderLine('X-RateLimit-Reset'),
                    ]);
                }

                return $response;
            });
    }

    /**
     * GitHub signals the primary limit with an exhausted quota and its reset
     * time, and a secondary limit with a Retry-After header. Both may come as
     * a 403 instead of a 429.
     */
    protected function rateLimitRetryAfter(Response $response): ?int
    {
        if (! in_array($response->status(), [403, 429], true)) {
            return null;
        }

        if ($response->header('Retry-After') !== '') {
            return max(1, (int) $response->header('Retry-After'));
        }

        if ($response->header('X-RateLimit-Remaining') === '0') {
            return max(1, (int) $response->header('X-RateLimit-Reset') - time());
        }

        return null;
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

            do {
                $response = $this->http->get("/repos/{$this->repositoryIdentifier}/tags", [
                    'per_page' => $perPage,
                    'page' => $page,
                ]);

                if ($response->failed()) {
                    throw new GitProviderException(
                        "Failed to fetch tags from GitHub: {$response->body()}"
                    );
                }

                $pageTags = $response->json();

                foreach ($pageTags as $tag) {
                    $tags[] = [
                        'name' => $tag['name'],
                        'commit' => $tag['commit']['sha'],
                    ];
                }

                $page++;
            } while (count($pageTags) === $perPage);

            return $tags;
        } catch (\Exception $e) {
            Log::error('GitHub API error fetching tags', [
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

            do {
                $response = $this->http->get("/repos/{$this->repositoryIdentifier}/branches", [
                    'per_page' => $perPage,
                    'page' => $page,
                ]);

                if ($response->failed()) {
                    throw new GitProviderException(
                        "Failed to fetch branches from GitHub: {$response->body()}"
                    );
                }

                $pageBranches = $response->json();

                foreach ($pageBranches as $branch) {
                    $branches[] = [
                        'name' => $branch['name'],
                        'commit' => $branch['commit']['sha'],
                    ];
                }

                $page++;
            } while (count($pageBranches) === $perPage);

            return $branches;
        } catch (\Exception $e) {
            Log::error('GitHub API error fetching branches', [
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
            $response = $this->http->get("/repos/{$this->repositoryIdentifier}/contents/{$path}", [
                'ref' => $ref,
            ]);

            if ($response->status() === 404) {
                return null;
            }

            if ($response->failed()) {
                throw new GitProviderException(
                    "Failed to fetch file from GitHub: {$response->body()}"
                );
            }

            $data = $response->json();

            // GitHub leaves out the content of files over 1 MB, unless asked for the raw file
            if (($data['encoding'] ?? null) === 'none') {
                $response = (clone $this->http)
                    ->accept('application/vnd.github.raw+json')
                    ->get("/repos/{$this->repositoryIdentifier}/contents/{$path}", ['ref' => $ref]);

                if ($response->failed()) {
                    throw new GitProviderException("Failed to fetch file from GitHub: {$response->body()}");
                }

                return $response->body();
            }

            // GitHub returns file content as base64
            if (isset($data['content']) && $data['type'] === 'file') {
                return base64_decode(str_replace("\n", '', $data['content']));
            }

            return null;
        } catch (\Exception $e) {
            Log::error('GitHub API error fetching file content', [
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
            $path = trim($path, '/');

            $response = $this->http->get("/repos/{$this->repositoryIdentifier}/contents/{$path}", [
                'ref' => $ref,
            ]);

            if ($response->status() === 404) {
                return [];
            }

            if ($response->failed()) {
                throw new GitProviderException(
                    "Failed to list directory on GitHub: {$response->body()}"
                );
            }

            $data = $response->json();

            // A file path yields a single object; only a directory yields a list of entries
            if (! is_array($data) || ! array_is_list($data)) {
                return [];
            }

            $entries = [];

            foreach ($data as $entry) {
                $entries[] = [
                    'name' => (string) $entry['name'],
                    'type' => ($entry['type'] ?? null) === 'dir' ? 'dir' : 'file',
                ];
            }

            return $entries;
        } catch (GitProviderException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('GitHub API error listing directory', [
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
        $branch ??= $this->getJson("/repos/{$this->repositoryIdentifier}", [], 'read the repository')->json('default_branch');
        $response = $this->getJson("/repos/{$this->repositoryIdentifier}/branches/".rawurlencode((string) $branch), [], "find the branch {$branch}");

        return $this->branchRef($branch, $response->json('commit.sha'));
    }

    /**
     * @return array<int, string>
     */
    public function findFiles(string $commit, string $name): array
    {
        $response = $this->getJson("/repos/{$this->repositoryIdentifier}/git/trees/{$commit}", ['recursive' => 1], 'list the files');

        return collect((array) $response->json('tree'))
            ->filter(fn (array $entry) => $entry['type'] === 'blob' && basename($entry['path']) === $name)
            ->pluck('path')
            ->values()
            ->all();
    }

    public function getLastCommit(string $commit, string $path): ?CommitData
    {
        $response = $this->getJson("/repos/{$this->repositoryIdentifier}/commits", ['sha' => $commit, 'path' => $path, 'per_page' => 1], 'read the history');

        return $this->commitData($response->json('0.sha'), $response->json('0.commit.committer.date'));
    }

    public function ensureRepositoryAccess(): void
    {
        $this->ensureApiAccess("/repos/{$this->repositoryIdentifier}", $this->accessFailureMessage(...));
    }

    public function ensureRefResolves(string $ref): void
    {
        // The Git database endpoint, unlike /commits, leaves out the diff
        $this->ensureApiAccess("/repos/{$this->repositoryIdentifier}/git/commits/{$ref}", $this->accessFailureMessage(...));
    }

    protected function accessFailureMessage(?int $status): string
    {
        $repository = $this->repositoryIdentifier;

        if ($status === null) {
            return 'Could not connect to GitHub. Try again later, and check that GitHub is reachable from Pricore if this persists.';
        }

        if (! $this->hasCredential('token')) {
            return 'No GitHub token is available for this repository. '.static::CREDENTIALS_HINT;
        }

        return match ($status) {
            401 => 'GitHub rejected the token (HTTP 401). It may have expired or been revoked. '.static::CREDENTIALS_HINT,
            403 => "GitHub denied access to {$repository} (HTTP 403). A classic token needs the repo scope, and a fine-grained token needs access to this repository with read permission on Contents. Organizations using SAML SSO must also authorize the token. ".static::CREDENTIALS_HINT,
            404 => "GitHub could not find {$repository} (HTTP 404). Check the repository path, and that the token can access it: a classic token needs the repo scope, and a fine-grained token must include this repository. GitHub hides repositories a token cannot access. ".static::CREDENTIALS_HINT,
            default => "GitHub responded with HTTP {$status} for {$repository}. Try again later.",
        };
    }

    public function getRepositoryUrl(): string
    {
        return "git@github.com:{$this->repositoryIdentifier}.git";
    }

    /**
     * @return array{id: int, active: bool, config: array<string, mixed>}
     */
    public function createWebhook(string $url, string $secret): array
    {
        try {
            $response = $this->http->post("/repos/{$this->repositoryIdentifier}/hooks", [
                'name' => 'web',
                'active' => true,
                'events' => ['push', 'release', 'delete'],
                'config' => [
                    'url' => $url,
                    'content_type' => 'json',
                    'secret' => $secret,
                    'insecure_ssl' => '0',
                ],
            ]);

            if ($response->failed()) {
                throw new GitProviderException(
                    "Failed to create webhook at GitHub: {$response->body()}"
                );
            }

            return $response->json();
        } catch (GitProviderException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('GitHub API error creating webhook', [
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
            $response = $this->http->delete("/repos/{$this->repositoryIdentifier}/hooks/{$hookId}");

            if ($response->status() !== 404 && $response->failed()) {
                throw new GitProviderException(
                    "Failed to delete webhook at GitHub: {$response->body()}"
                );
            }
        } catch (GitProviderException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('GitHub API error deleting webhook', [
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
            /** @var Response $response */
            // withOptions() changes the client in place; the sink must not outlive this request
            $response = (clone $this->http)
                ->withOptions(['sink' => $outputPath])
                ->get("/repos/{$this->repositoryIdentifier}/zipball/{$ref}");

            return $response->successful() && file_exists($outputPath);
        } catch (GitProviderRateLimitedException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::warning('GitHub API error downloading archive', [
                'repository' => $this->repositoryIdentifier,
                'ref' => $ref,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    public function pingWebhook(int $hookId): void
    {
        try {
            $response = $this->http->post("/repos/{$this->repositoryIdentifier}/hooks/{$hookId}/pings");

            if ($response->failed()) {
                throw new GitProviderException(
                    "Failed to ping webhook at GitHub: {$response->body()}"
                );
            }
        } catch (GitProviderException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('GitHub API error pinging webhook', [
                'repository' => $this->repositoryIdentifier,
                'hookId' => $hookId,
                'error' => $e->getMessage(),
            ]);

            throw new GitProviderException(
                "Failed to ping webhook: {$e->getMessage()}",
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
                $owners[] = $userResponse->json('login');
            }

            $organizations = [];
            $page = 1;
            do {
                $response = $this->http->get('/user/orgs', [
                    'per_page' => 100,
                    'page' => $page,
                ]);

                if ($response->failed()) {
                    break;
                }

                $orgs = $response->json();
                foreach ($orgs as $org) {
                    $organizations[] = $org['login'];
                }

                $page++;
            } while (count($orgs) === 100);

            // Fine-grained tokens cannot list organization memberships, so /user/orgs
            // comes back empty for them.
            if ($organizations === []) {
                $organizations = $this->getOrganizationsFromRepositories();
            }

            return array_values(array_unique([...$owners, ...$organizations]));
        } catch (\Exception $e) {
            Log::error('GitHub API error fetching owners', [
                'error' => $e->getMessage(),
            ]);

            throw new GitProviderException(
                "Failed to fetch owners: {$e->getMessage()}",
                previous: $e
            );
        }
    }

    /**
     * Organizations that own a repository the token can reach.
     *
     * @return array<int, string>
     */
    protected function getOrganizationsFromRepositories(): array
    {
        $organizations = [];
        $page = 1;

        do {
            $response = $this->http->get('/user/repos', [
                'per_page' => 100,
                'page' => $page,
                'affiliation' => 'collaborator,organization_member',
            ]);

            if ($response->failed()) {
                break;
            }

            $repos = $response->json();
            foreach ($repos as $repo) {
                if (($repo['owner']['type'] ?? null) === 'Organization') {
                    $organizations[] = $repo['owner']['login'];
                }
            }

            $page++;
        } while (count($repos) === 100);

        return $organizations;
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

            $isAuthenticatedUser = $owner && $this->isAuthenticatedUser($owner);
            $endpoint = match (true) {
                ! $owner, $isAuthenticatedUser => '/user/repos',
                default => "/orgs/{$owner}/repos",
            };
            $params = match (true) {
                ! $owner => ['per_page' => $perPage, 'sort' => 'updated', 'affiliation' => 'owner,collaborator,organization_member'],
                $isAuthenticatedUser => ['per_page' => $perPage, 'sort' => 'updated', 'affiliation' => 'owner'],
                default => ['per_page' => $perPage, 'sort' => 'updated', 'type' => 'all'],
            };

            do {
                $response = $this->http->get($endpoint, array_merge($params, ['page' => $page]));

                if ($response->failed()) {
                    throw new GitProviderException(
                        "Failed to fetch repositories from GitHub: {$response->body()}"
                    );
                }

                $pageRepos = $response->json();

                foreach ($pageRepos as $repo) {
                    $repositories[] = RepositorySuggestionData::fromGitHubArray($repo);
                }

                $page++;
            } while (count($pageRepos) === $perPage);

            return $repositories;
        } catch (\Exception $e) {
            Log::error('GitHub API error fetching repositories', [
                'error' => $e->getMessage(),
            ]);

            throw new GitProviderException(
                "Failed to fetch repositories: {$e->getMessage()}",
                previous: $e
            );
        }
    }

    protected function isAuthenticatedUser(string $owner): bool
    {
        try {
            $response = $this->http->get('/user');

            return $response->successful() && $response->json('login') === $owner;
        } catch (\Exception) {
            return false;
        }
    }
}
