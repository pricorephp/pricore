<?php

namespace App\Domains\Package\Http\Controllers;

use App\Domains\Activity\Actions\DispatchSecurityEventAction;
use App\Domains\Activity\Contracts\Enums\SecurityEventType;
use App\Domains\Package\Contracts\Interfaces\PackageAccessResolverInterface;
use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\Package;
use App\Models\PackageVersion;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class PackageVersionController extends Controller
{
    public function __construct(
        protected PackageAccessResolverInterface $packageAccessResolver,
    ) {}

    public function destroy(
        Request $request,
        Organization $organization,
        Package $package,
        PackageVersion $version,
        DispatchSecurityEventAction $dispatchSecurityEventAction,
    ): RedirectResponse {
        if ($package->organization_uuid !== $organization->uuid || ! $this->packageAccessResolver->canAccess($request->user(), $package)) {
            abort(404);
        }

        if ($version->package_uuid !== $package->uuid) {
            abort(404);
        }

        if (! $request->user()?->can('deleteRepository', $organization)) {
            abort(403);
        }

        $version->delete();

        $dispatchSecurityEventAction->handle(
            type: SecurityEventType::PackageVersionDeleted,
            organization: $organization,
            subject: $version,
            changes: ['before' => ['package' => $package->name, 'version' => $version->version]],
        );

        return redirect()
            ->back()
            ->with('status', 'Version deleted successfully.');
    }
}
