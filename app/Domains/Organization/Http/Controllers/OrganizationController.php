<?php

namespace App\Domains\Organization\Http\Controllers;

use App\Domains\Activity\Contracts\Data\ActivityLogData;
use App\Domains\Organization\Actions\BuildOnboardingChecklistAction;
use App\Domains\Organization\Actions\BuildOrganizationStatsAction;
use App\Domains\Organization\Actions\CreateOrganizationAction;
use App\Domains\Organization\Contracts\Data\GitCredentialData;
use App\Domains\Organization\Contracts\Data\OrganizationData;
use App\Domains\Organization\Requests\StoreOrganizationRequest;
use App\Domains\Package\Contracts\Data\FrequentPackageData;
use App\Domains\Package\Contracts\Interfaces\PackageAccessResolverInterface;
use App\Domains\Repository\Actions\BuildRepositoryHealthAction;
use App\Domains\Repository\Contracts\Enums\RepositorySyncStatus;
use App\Domains\Security\Actions\BuildSecurityStatsAction;
use App\Domains\Security\Actions\CollectRelevantVersionUuidsAction;
use App\Domains\Security\Contracts\Data\AdvisorySyncStatusData;
use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\User;
use App\Models\UserGitCredential;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class OrganizationController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        protected CreateOrganizationAction $createOrganization,
        protected BuildOrganizationStatsAction $buildStats,
        protected BuildOnboardingChecklistAction $buildOnboarding,
        protected BuildRepositoryHealthAction $buildRepositoryHealthAction,
        protected BuildSecurityStatsAction $buildSecurityStatsAction,
        protected CollectRelevantVersionUuidsAction $collectRelevantVersionUuidsAction,
        protected PackageAccessResolverInterface $packageAccessResolver,
    ) {}

    public function index(): RedirectResponse
    {
        return redirect('/');
    }

    public function show(Organization $organization): Response
    {
        $this->authorize('view', $organization);

        /** @var User $user */
        $user = auth()->user();

        $gitCredentials = fn () => once(fn () => $user->gitCredentials()
            ->orderBy('provider')
            ->oldest()
            ->get());
        $repositoryCounts = fn () => once(fn () => $this->repositoryCounts($organization));

        return Inertia::render('organizations/show', [
            'organization' => fn () => OrganizationData::fromModel($organization),
            'stats' => fn () => $this->buildStats->handle($organization, $user, array_sum($repositoryCounts())),
            'onboarding' => fn () => $this->buildOnboarding->handle($organization, $user),
            'configuredProviders' => fn () => $gitCredentials()
                ->map(fn (UserGitCredential $credential) => $credential->provider->value)
                ->unique()
                ->values()
                ->all(),
            'gitCredentials' => fn () => $gitCredentials()->map(fn (UserGitCredential $credential) => GitCredentialData::fromModel($credential)),
            'repositories' => fn () => [
                'items' => $this->buildRepositoryHealthAction->handle($organization, $user),
                'counts' => $repositoryCounts(),
            ],
            'securityStats' => Inertia::defer(fn () => $this->buildSecurityStatsAction->handle(
                $organization,
                $this->collectRelevantVersionUuidsAction->handle(
                    $organization,
                    $this->packageAccessResolver->visiblePackagesQuery($user, $organization),
                    forAdvisoryJoin: true,
                ),
            )),
            'advisorySyncStatus' => fn () => AdvisorySyncStatusData::current(),
            'activityLogs' => Inertia::defer(fn () => $organization->activityLogs()
                ->withoutHiddenPackages($this->packageAccessResolver->visiblePackagesQuery($user, $organization))
                ->with('actor')
                ->orderByDesc('created_at')
                ->limit(20)
                ->get()
                ->map(fn ($log) => ActivityLogData::fromModel($log))
            ),
            'frequentPackages' => Inertia::defer(fn () => $this->packageAccessResolver->visiblePackagesQuery($user, $organization)
                ->leftJoin('package_views', function ($join) use ($user) {
                    $join->on('packages.uuid', '=', 'package_views.package_uuid')
                        ->where('package_views.user_uuid', $user->uuid);
                })
                ->orderByDesc(DB::raw('COALESCE(package_views.view_count, 0)'))
                ->orderByRaw('packages.mirror_uuid is not null')
                ->orderBy('packages.name')
                ->select('packages.*', DB::raw('COALESCE(package_views.view_count, 0) as user_view_count'))
                ->withLatestStableVersion()
                ->limit(10)
                ->get()
                ->map(fn ($p) => FrequentPackageData::fromModel($p))
            ),
        ]);
    }

    /**
     * @return array{success: int, danger: int, pending: int}
     */
    private function repositoryCounts(Organization $organization): array
    {
        $counts = $organization->repositories()
            ->selectRaw('COALESCE(sync_status, ?) AS status_group, COUNT(*) AS total', [RepositorySyncStatus::Pending->value])
            ->groupBy('status_group')
            ->toBase()
            ->pluck('total', 'status_group');

        return [
            'success' => (int) $counts->get(RepositorySyncStatus::Ok->value, 0),
            'danger' => (int) $counts->get(RepositorySyncStatus::Failed->value, 0),
            'pending' => (int) $counts->get(RepositorySyncStatus::Pending->value, 0),
        ];
    }

    public function store(StoreOrganizationRequest $request): RedirectResponse
    {
        $user = auth()->user();

        if ($user === null) {
            abort(401);
        }

        $organization = $this->createOrganization->handle(
            name: $request->validated('name'),
            ownerUuid: $user->uuid
        );

        return redirect()->route('organizations.show', $organization->slug)
            ->with('status', 'Organization created successfully.');
    }

    public function destroy(Organization $organization): RedirectResponse
    {
        $this->authorize('delete', $organization);

        $organization->delete();

        return redirect()->route('dashboard')
            ->with('status', 'Organization deleted successfully.');
    }
}
