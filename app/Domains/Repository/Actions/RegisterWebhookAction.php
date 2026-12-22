<?php

namespace App\Domains\Repository\Actions;

use App\Domains\Repository\Contracts\Enums\WebhookRegistrationStatus;
use App\Domains\Repository\Exceptions\GitProviderRateLimitedException;
use App\Domains\Repository\Jobs\Middleware\ReleaseWhenRateLimited;
use App\Domains\Repository\Jobs\RegisterWebhookJob;
use App\Models\Repository;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class RegisterWebhookAction
{
    public function __construct(
        protected CreateProviderWebhookTask $createProviderWebhookTask,
    ) {}

    /**
     * Register a webhook for the given repository. While the provider is rate
     * limited, the registration is queued until the limit resets.
     */
    public function handle(Repository $repository): WebhookRegistrationStatus
    {
        if (! $repository->provider->supportsWebhooks()) {
            return WebhookRegistrationStatus::Failed;
        }

        if (! $repository->provider->supportsAutomaticWebhooks()) {
            return $this->activateManualWebhook($repository);
        }

        $retryAfter = ReleaseWhenRateLimited::secondsLeft($repository);

        if ($retryAfter > 0) {
            return $this->queue($repository, $retryAfter);
        }

        try {
            $this->createProviderWebhookTask->handle($repository);

            return WebhookRegistrationStatus::Registered;
        } catch (\Exception $e) {
            $rateLimit = GitProviderRateLimitedException::find($e);

            if ($rateLimit !== null) {
                ReleaseWhenRateLimited::remember($repository, $rateLimit->retryAfter);

                return $this->queue($repository, $rateLimit->retryAfter);
            }

            Log::error('Failed to register webhook', [
                'repository' => $repository->uuid,
                'error' => $e->getMessage(),
            ]);

            return WebhookRegistrationStatus::Failed;
        }
    }

    protected function queue(Repository $repository, int $retryAfter): WebhookRegistrationStatus
    {
        RegisterWebhookJob::dispatch($repository)->delay($retryAfter);

        return WebhookRegistrationStatus::Queued;
    }

    protected function activateManualWebhook(Repository $repository): WebhookRegistrationStatus
    {
        $repository->update([
            'webhook_id' => 'manual',
            'webhook_secret' => Str::random(40),
        ]);

        return WebhookRegistrationStatus::Registered;
    }
}
