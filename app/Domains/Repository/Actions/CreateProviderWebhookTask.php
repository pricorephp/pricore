<?php

namespace App\Domains\Repository\Actions;

use App\Domains\Repository\Exceptions\GitProviderRateLimitedException;
use App\Domains\Repository\Services\GitProviders\GitProviderFactory;
use App\Models\Repository;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class CreateProviderWebhookTask
{
    /**
     * Create the repository's webhook at its provider, replacing the existing one.
     */
    public function handle(Repository $repository): void
    {
        $provider = GitProviderFactory::make($repository);

        if ($repository->webhook_id) {
            try {
                $provider->deleteWebhook($repository->webhook_id);
            } catch (\Exception $e) {
                // Going on would leave the old webhook next to the new one
                if (GitProviderRateLimitedException::find($e) !== null) {
                    throw $e;
                }

                Log::warning('Failed to delete old webhook, continuing with registration', [
                    'repository' => $repository->uuid,
                    'webhook_id' => $repository->webhook_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $secret = Str::random(40);
        $callbackUrl = route($repository->provider->webhookRouteName(), $repository->uuid);

        $result = $provider->createWebhook($callbackUrl, $secret);

        $repository->update([
            'webhook_id' => (string) $result['id'],
            'webhook_secret' => $secret,
        ]);
    }
}
