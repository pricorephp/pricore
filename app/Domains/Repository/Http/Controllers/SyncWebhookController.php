<?php

namespace App\Domains\Repository\Http\Controllers;

use App\Domains\Repository\Actions\RegisterWebhookAction;
use App\Domains\Repository\Contracts\Enums\WebhookRegistrationStatus;
use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\Repository;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;

class SyncWebhookController extends Controller
{
    use AuthorizesRequests;

    public function __invoke(
        Organization $organization,
        Repository $repository,
        RegisterWebhookAction $registerWebhookAction,
    ): RedirectResponse {
        $this->authorize('deleteRepository', $organization);

        [$key, $message] = match ($registerWebhookAction->handle($repository)) {
            WebhookRegistrationStatus::Registered => ['status', 'Webhook registered successfully.'],
            WebhookRegistrationStatus::Queued => ['status', 'The Git provider rate limit was reached. The webhook will be registered once it resets.'],
            WebhookRegistrationStatus::Failed => ['error', 'Failed to register webhook. Check the repository credentials and try again.'],
        };

        return redirect()->back()->with($key, $message);
    }
}
