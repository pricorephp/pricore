<?php

namespace App\Domains\Repository\Jobs\Middleware;

use App\Domains\Project\Jobs\SyncRepositoryProjectsJob;
use App\Domains\Repository\Exceptions\GitProviderRateLimitedException;
use App\Domains\Repository\Jobs\RegisterWebhookJob;
use App\Domains\Repository\Jobs\RetryDistArchivesJob;
use App\Domains\Repository\Jobs\SyncRefJob;
use App\Domains\Repository\Jobs\SyncRepositoryJob;
use App\Models\Repository;
use Closure;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Puts a job back on the queue until the provider's rate limit resets instead
 * of sleeping in the worker. The first job to hit the limit records when it
 * resets, so the other jobs using the same credential wait without making
 * requests: providers count requests per account, not per repository.
 */
class ReleaseWhenRateLimited
{
    public function __construct(
        protected string $scope,
    ) {}

    public static function for(Repository $repository): self
    {
        return new self(self::scope($repository));
    }

    /**
     * What shares a rate limit with the repository: its credential, or only
     * itself when none is linked.
     */
    public static function scope(Repository $repository): string
    {
        return $repository->git_credential_uuid ?? $repository->uuid;
    }

    public static function remember(Repository $repository, int $retryAfter): void
    {
        self::for($repository)->store($retryAfter);
    }

    /**
     * Seconds until the repository's provider accepts requests again, 0 when it
     * is not known to be limited.
     */
    public static function secondsLeft(Repository $repository): int
    {
        return self::for($repository)->remaining();
    }

    public function handle(SyncRefJob|SyncRepositoryJob|RetryDistArchivesJob|RegisterWebhookJob|SyncRepositoryProjectsJob $job, Closure $next): void
    {
        $remaining = $this->remaining();

        if ($remaining > 0) {
            $job->release($remaining);

            return;
        }

        try {
            $next($job);
        } catch (Throwable $e) {
            $rateLimit = GitProviderRateLimitedException::find($e);

            if ($rateLimit === null) {
                throw $e;
            }

            $this->store($rateLimit->retryAfter);

            $job->release($rateLimit->retryAfter);
        }
    }

    protected function store(int $retryAfter): void
    {
        Cache::put($this->key(), now()->getTimestamp() + $retryAfter, $retryAfter);
    }

    protected function remaining(): int
    {
        $resetsAt = Cache::get($this->key());

        return is_int($resetsAt) ? max(0, $resetsAt - now()->getTimestamp()) : 0;
    }

    protected function key(): string
    {
        return "git-provider-rate-limit:{$this->scope}";
    }
}
