<?php

namespace App\Domains\Repository\Services\GitProviders;

use App\Domains\Repository\Contracts\Data\CommitData;
use App\Domains\Repository\Contracts\Data\RefData;
use App\Domains\Repository\Contracts\Interfaces\GitProviderInterface;
use App\Domains\Repository\Exceptions\GitProviderException;
use App\Domains\Repository\Exceptions\GitProviderRateLimitedException;
use App\Domains\Repository\Services\Archive\ZipSubtreeExtractor;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use ZipArchive;

abstract class AbstractGitProvider implements GitProviderInterface
{
    protected const CREDENTIALS_HINT = 'Pricore connects with the Git credentials of the person who added this repository; they can update them under Settings > Git Providers.';

    protected PendingRequest $http;

    private bool $archiveRateLimited = false;

    /**
     * Whole-repository archives this instance already downloaded, keyed by ref.
     * A sync builds one provider per ref, so every package cut from that ref
     * shares a single download.
     *
     * @var array<string, string>
     */
    protected array $fullArchives = [];

    /** @var array<string, true> Full downloads that failed during this ref job. */
    private array $failedArchives = [];

    /**
     * @param  array<string, mixed>  $credentials
     */
    public function __construct(
        protected string $repositoryIdentifier,
        protected array $credentials,
        private bool $shareRootArchive = true,
    ) {
        $this->http = $this->configureHttpClient();
    }

    public function __destruct()
    {
        foreach ($this->fullArchives as $tempPath) {
            if (file_exists($tempPath)) {
                unlink($tempPath);
            }
        }
    }

    /**
     * Configure the HTTP client with authentication and base URL.
     */
    abstract protected function configureHttpClient(): PendingRequest;

    /**
     * Retry server errors with backoff. A rate limit is not waited out here: it
     * can last far longer than a worker may run, so it is thrown for the job to
     * be released until the limit resets.
     */
    protected function withRetries(PendingRequest $http): PendingRequest
    {
        return $http->retry(
            times: 3,
            // Exponential backoff: 1s, 5s
            sleepMilliseconds: fn (int $attempt) => (int) (1000 * pow(5, $attempt - 1)),
            when: function (\Throwable $exception): bool {
                $response = $exception instanceof RequestException ? $exception->response : null;

                if (! $response) {
                    return false;
                }

                $retryAfter = $this->rateLimitRetryAfter($response);

                if ($retryAfter !== null) {
                    Log::warning('Git provider rate limit hit', [
                        'provider' => class_basename($this),
                        'repository' => $this->repositoryIdentifier,
                        'retry_after' => $retryAfter,
                    ]);

                    throw new GitProviderRateLimitedException($retryAfter);
                }

                return $response->serverError();
            },
            throw: false,
        );
    }

    /**
     * Seconds until the provider accepts requests again, or null when the
     * response is not a rate limit.
     */
    protected function rateLimitRetryAfter(Response $response): ?int
    {
        if ($response->status() !== 429) {
            return null;
        }

        return max(1, (int) ($response->header('Retry-After') ?: 60));
    }

    /**
     * Request $path from the provider's API. The failure message ends up
     * in the sync log, where it is all a user has to go on, so it is left to the
     * provider to word: a null status means the provider could not be reached.
     *
     * @param  callable(?int): string  $failureMessage
     */
    protected function ensureApiAccess(string $path, callable $failureMessage): void
    {
        try {
            $response = $this->http->get($path);
        } catch (GitProviderRateLimitedException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Git provider API error checking repository access', [
                'provider' => class_basename($this),
                'repository' => $this->repositoryIdentifier,
                'error' => $e->getMessage(),
            ]);

            throw new GitProviderException($failureMessage(null), previous: $e);
        }

        if (! $response->successful()) {
            throw new GitProviderException($failureMessage($response->status()));
        }
    }

    /**
     * @param  array<string, mixed>  $query
     *
     * @throws GitProviderException
     */
    protected function getJson(string $path, array $query, string $purpose): Response
    {
        try {
            // An empty query would drop the one in $path
            $response = $this->http->get($path, $query ?: null);
        } catch (GitProviderException $e) {
            throw $e;
        } catch (\Exception $e) {
            throw new GitProviderException("Failed to {$purpose}: {$e->getMessage()}", previous: $e);
        }

        if ($response->failed()) {
            throw new GitProviderException("Failed to {$purpose}: the Git provider responded with HTTP {$response->status()}.");
        }

        return $response;
    }

    /**
     * @throws GitProviderException
     */
    protected function branchRef(?string $branch, mixed $commit): RefData
    {
        if ($branch === null || ! is_string($commit) || $commit === '') {
            throw new GitProviderException('The repository has no commits yet.');
        }

        return new RefData(name: $branch, commit: $commit);
    }

    protected function commitData(mixed $sha, mixed $committedAt): ?CommitData
    {
        return is_string($sha)
            ? new CommitData($sha, is_string($committedAt) ? CarbonImmutable::parse($committedAt)->setTimezone(config('app.timezone')) : null)
            : null;
    }

    /**
     * Download the whole repository at $ref. Provider archive endpoints have no
     * path filter, so subdirectory archives are cut from this locally.
     */
    abstract protected function downloadFullArchive(string $ref, string $outputPath): bool;

    public function downloadArchive(string $ref, string $outputPath, ?string $path = null): bool
    {
        $path = trim((string) $path, '/');

        // A root-only repository never needs a second copy of the full zip.
        if ($path === '' && ! $this->shareRootArchive) {
            return $this->downloadVerifiedArchive($ref, $outputPath);
        }

        $fullArchive = $this->fullArchive($ref);

        if ($fullArchive === null) {
            return false;
        }

        if ($path === '') {
            return copy($fullArchive, $outputPath);
        }

        return (new ZipSubtreeExtractor)->extract(
            $fullArchive,
            $outputPath,
            $path,
            ZipSubtreeExtractor::prefixFor($path, $ref),
        );
    }

    /**
     * Whatever the provider answered with is stored and served as a package
     * archive, so anything that is not a zip is discarded.
     */
    protected function downloadVerifiedArchive(string $ref, string $outputPath): bool
    {
        // The first limit schedules one retry for this commit. Its siblings
        // still need failure markers, but must not hit the endpoint again.
        if ($this->archiveRateLimited) {
            return false;
        }

        try {
            if (! $this->downloadFullArchive($ref, $outputPath)) {
                return false;
            }
        } catch (GitProviderRateLimitedException $e) {
            $this->archiveRateLimited = true;
            if (file_exists($outputPath)) {
                unlink($outputPath);
            }

            throw $e;
        }

        $zip = new ZipArchive;

        if ($zip->open($outputPath, ZipArchive::RDONLY) === true) {
            $zip->close();

            return true;
        }

        Log::warning('Discarded a downloaded archive that is not a zip file', [
            'provider' => class_basename($this),
            'repository' => $this->repositoryIdentifier,
            'ref' => $ref,
        ]);

        if (file_exists($outputPath)) {
            unlink($outputPath);
        }

        return false;
    }

    protected function fullArchive(string $ref): ?string
    {
        if (isset($this->failedArchives[$ref])) {
            return null;
        }

        $cached = $this->fullArchives[$ref] ?? null;

        if ($cached !== null && file_exists($cached)) {
            return $cached;
        }

        $tempPath = sys_get_temp_dir().'/pricore-archive-'.Str::random(16).'.zip';

        try {
            if (! $this->downloadVerifiedArchive($ref, $tempPath)) {
                return null;
            }

            $this->fullArchives[$ref] = $tempPath;

            return $tempPath;
        } finally {
            // A failed download affects every sibling, a missing subtree only one.
            if (($this->fullArchives[$ref] ?? null) !== $tempPath) {
                $this->failedArchives[$ref] = true;

                if (file_exists($tempPath)) {
                    unlink($tempPath);
                }
            }
        }
    }

    public function getRepositoryIdentifier(): string
    {
        return $this->repositoryIdentifier;
    }

    protected function getCredential(string $key, mixed $default = null): mixed
    {
        return $this->credentials[$key] ?? $default;
    }

    protected function hasCredential(string $key): bool
    {
        return isset($this->credentials[$key]);
    }
}
