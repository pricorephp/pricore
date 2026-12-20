<?php

namespace App\Domains\Token\Http\Controllers;

use App\Domains\Activity\Actions\RecordActivityTask;
use App\Domains\Activity\Contracts\Enums\ActivityType;
use App\Http\Controllers\Controller;
use App\Models\Organization;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class UpdateAnonymousAccessController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        protected RecordActivityTask $recordActivityTask,
    ) {}

    public function __invoke(Request $request, Organization $organization): RedirectResponse
    {
        $this->authorize('update', $organization);

        abort_unless(Organization::anonymousAccessAvailable(), 403, 'Anonymous access is turned off on this instance.');

        $validated = $request->validate([
            'anonymous_access_enabled' => ['required', 'boolean'],
        ]);

        $organization->anonymous_access_enabled = (bool) $validated['anonymous_access_enabled'];

        if (! $organization->isDirty('anonymous_access_enabled')) {
            return redirect()->back();
        }

        $organization->save();

        $this->recordActivityTask->handle(
            organization: $organization,
            type: $organization->anonymous_access_enabled
                ? ActivityType::AnonymousAccessEnabled
                : ActivityType::AnonymousAccessDisabled,
            actor: $request->user(),
        );

        return redirect()->back()->with('status', $organization->anonymous_access_enabled
            ? 'Anonymous access enabled.'
            : 'Anonymous access disabled.');
    }
}
