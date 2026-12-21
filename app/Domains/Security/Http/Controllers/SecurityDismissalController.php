<?php

namespace App\Domains\Security\Http\Controllers;

use App\Domains\Package\Contracts\Interfaces\PackageAccessResolverInterface;
use App\Domains\Security\Actions\DismissAdvisoriesAction;
use App\Domains\Security\Actions\RestoreAdvisoriesAction;
use App\Domains\Security\Contracts\Enums\DismissalReason;
use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\Package;
use App\Models\SecurityAdvisoryMatch;
use App\Models\SecurityDismissal;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SecurityDismissalController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        protected PackageAccessResolverInterface $packageAccessResolver,
    ) {}

    public function store(
        Request $request,
        Organization $organization,
        #[CurrentUser] User $user,
        DismissAdvisoriesAction $dismissAdvisoriesAction,
    ): RedirectResponse {
        $this->authorize('managePackages', $organization);

        $validated = $request->validate([
            'package' => ['required', 'uuid'],
            'dependency_name' => ['nullable', 'string', 'max:255'],
            'advisories' => ['required', 'array', 'max:1000'],
            'advisories.*' => ['uuid', 'distinct'],
            'reason' => ['required', Rule::enum(DismissalReason::class)],
            'note' => ['nullable', 'string', 'max:1000'],
            'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
        ]);

        $package = $this->visiblePackages($user, $organization)->where('packages.uuid', $validated['package'])->firstOrFail();
        $dependencyName = $validated['dependency_name'] ?? null;

        $advisoryUuids = SecurityAdvisoryMatch::query()
            ->whereIn('package_version_uuid', $package->versions()->select('uuid'))
            ->whereIn('security_advisory_uuid', $validated['advisories'])
            ->whereRaw("LOWER(COALESCE(dependency_name, '')) = ?", [strtolower($dependencyName ?? '')])
            ->distinct()
            ->pluck('security_advisory_uuid')
            ->all();

        if ($advisoryUuids === []) {
            throw ValidationException::withMessages(['advisories' => 'These advisories no longer apply to the package.']);
        }

        $dismissAdvisoriesAction->handle(
            package: $package,
            dependencyName: $dependencyName,
            advisoryUuids: $advisoryUuids,
            reason: DismissalReason::from($validated['reason']),
            note: $validated['note'] ?? null,
            expiresAt: isset($validated['expires_in_days']) ? now()->addDays((int) $validated['expires_in_days']) : null,
            user: $user,
        );

        return redirect()->back()->with('status', count($advisoryUuids) === 1 ? 'Advisory dismissed.' : count($advisoryUuids).' advisories dismissed.');
    }

    public function destroy(
        Request $request,
        Organization $organization,
        #[CurrentUser] User $user,
        RestoreAdvisoriesAction $restoreAdvisoriesAction,
    ): RedirectResponse {
        $this->authorize('managePackages', $organization);

        $validated = $request->validate([
            'dismissals' => ['required', 'array', 'max:1000'],
            'dismissals.*' => ['uuid'],
        ]);

        $dismissals = SecurityDismissal::query()
            ->whereKey($validated['dismissals'])
            ->whereIn('package_uuid', $this->visiblePackages($user, $organization)->select('packages.uuid'))
            ->get();

        $restoreAdvisoriesAction->handle($dismissals, $user);

        return redirect()->back()->with('status', $dismissals->count() === 1 ? 'Advisory restored.' : "{$dismissals->count()} advisories restored.");
    }

    /**
     * @return Builder<Package>
     */
    protected function visiblePackages(User $user, Organization $organization): Builder
    {
        return $this->packageAccessResolver->visiblePackagesQuery($user, $organization);
    }
}
