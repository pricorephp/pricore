<?php

namespace App\Domains\Repository\Jobs;

use App\Domains\Repository\Actions\CreateProviderWebhookTask;
use App\Domains\Repository\Jobs\Middleware\ReleaseWhenRateLimited;
use App\Models\Repository;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Registers a webhook that a rate limit kept from being registered right away.
 */
class RegisterWebhookJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $maxExceptions = 1;

    public int $uniqueFor = 21600;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public Repository $repository,
    ) {}

    public function uniqueId(): string
    {
        return $this->repository->uuid;
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [ReleaseWhenRateLimited::for($this->repository)];
    }

    public function retryUntil(): Carbon
    {
        return now()->addHours(6);
    }

    public function handle(CreateProviderWebhookTask $createProviderWebhookTask): void
    {
        $createProviderWebhookTask->handle($this->repository);
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('Failed to register webhook', [
            'repository' => $this->repository->uuid,
            'error' => $exception?->getMessage(),
        ]);
    }
}
