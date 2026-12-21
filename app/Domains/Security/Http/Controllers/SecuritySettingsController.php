<?php

namespace App\Domains\Security\Http\Controllers;

use App\Domains\Organization\Contracts\Data\OrganizationData;
use App\Domains\Security\Actions\ScanOrganizationPackagesAction;
use App\Http\Controllers\Controller;
use App\Models\MalwareListing;
use App\Models\Organization;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SecuritySettingsController extends Controller
{
    use AuthorizesRequests;

    public function index(Organization $organization): Response
    {
        $this->authorize('viewSettings', $organization);

        return Inertia::render('organizations/settings/security', [
            'organization' => OrganizationData::fromModel($organization),
        ]);
    }

    public function update(Request $request, Organization $organization, ScanOrganizationPackagesAction $scanOrganizationPackagesAction): RedirectResponse
    {
        $this->authorize('viewSettings', $organization);

        $validated = $request->validate([
            'security_audits_enabled' => ['required', 'boolean'],
            'security_notifications_enabled' => ['required', 'boolean'],
            'malware_blocking_enabled' => ['sometimes', 'boolean'],
        ]);

        $organization->update($validated);

        // Advisory feed updates may have skipped this organization while disabled.
        if ($organization->wasChanged('security_audits_enabled') && $organization->security_audits_enabled) {
            $scanOrganizationPackagesAction->handle($organization);
        }

        // Blocked versions are left out of the metadata, which Composer only
        // fetches again when the package changed.
        if ($organization->wasChanged('malware_blocking_enabled')) {
            $organization->packages()
                ->whereNotNull('mirror_uuid')
                ->whereIn('name', MalwareListing::query()->select('package_name'))
                ->touch();
        }

        return redirect()->back()->with('status', 'Security settings updated.');
    }
}
