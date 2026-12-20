<?php

namespace App\Http\Middleware;

use App\Domains\Organization\Contracts\Data\OrganizationData;
use App\Domains\Organization\Contracts\Data\OrganizationPermissionsData;
use App\Domains\Organization\Contracts\Data\OrganizationSettingsNavigationItemData;
use App\Domains\Organization\Services\OrganizationSettingsNavigation;
use App\Domains\Scheduler\Actions\IsSchedulerMissingAction;
use App\Domains\Search\Actions\BuildRecentlyVisitedAction;
use App\Http\Data\AuthData;
use App\Http\Data\FlashData;
use App\Http\Data\RecentlyVisitedData;
use App\Http\Data\UserData;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Middleware;
use PricoreCloud\PricoreCloudServiceProvider;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'version' => config('app.version'),
            'auth' => new AuthData(
                user: $user ? UserData::fromModel($user) : null,
                organizations: $user
                    ? $user->organizations()->get()->map(function ($org) use ($user) {
                        $data = OrganizationData::fromModel($org);
                        $data->permissions = OrganizationPermissionsData::fromUserAndOrganization($user, $org);
                        $data->onTrial = $this->isOrganizationOnTrial($org);
                        $data->trialExpired = $this->isOrganizationTrialExpired($org);

                        return $data;
                    })->all()
                    : [],
            ),
            'recentlyVisited' => fn () => $this->recentlyVisitedData($request),
            'organizationSettingsNavigation' => fn () => $this->organizationSettingsNavigation($request),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            'cloud' => class_exists(PricoreCloudServiceProvider::class),
            'mcpEnabled' => (bool) config('pricore.mcp.enabled'),
            'schedulerMissing' => fn () => $user !== null && $this->schedulerMissingFor($user),
            'analytics' => $request->session()->get('analytics'),
            'flash' => new FlashData(
                status: $request->session()->get('status') ?? $request->session()->get('success'),
                error: $request->session()->get('error'),
            ),
        ];
    }

    /**
     * Only users who manage an organization can act on the warning.
     */
    private function schedulerMissingFor(User $user): bool
    {
        return app(IsSchedulerMissingAction::class)->handle()
            && $user->organizations()->get()->contains(fn (Organization $organization) => $user->can('viewSettings', $organization));
    }

    private function isOrganizationOnTrial(Organization $organization): ?bool
    {
        if (! class_exists(PricoreCloudServiceProvider::class)) {
            return null;
        }

        return $organization->isTrialing();
    }

    private function isOrganizationTrialExpired(Organization $organization): ?bool
    {
        if (! class_exists(PricoreCloudServiceProvider::class)) {
            return null;
        }

        return $organization->isTrialExpired();
    }

    /**
     * @return array<int, OrganizationSettingsNavigationItemData>
     */
    private function organizationSettingsNavigation(Request $request): array
    {
        $organizationSettingsNavigation = app(OrganizationSettingsNavigation::class);
        $organization = $request->route('organization');
        $user = $request->user();

        if ($organizationSettingsNavigation->isEmpty() || ! $user || ! $organization instanceof Organization || ! $user->can('view', $organization)) {
            return [];
        }

        return $organizationSettingsNavigation->visibleFor($organization, $user);
    }

    private function recentlyVisitedData(Request $request): RecentlyVisitedData
    {
        $organization = $request->route('organization');
        $user = $request->user();

        if (! $user || ! $organization instanceof Organization || ! $user->can('view', $organization)) {
            return new RecentlyVisitedData(packages: [], repositories: []);
        }

        return app(BuildRecentlyVisitedAction::class)->handle($user, $organization);
    }
}
