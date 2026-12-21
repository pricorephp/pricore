<?php

namespace App\Domains\Security\Http\Controllers;

use App\Domains\Organization\Contracts\Data\OrganizationData;
use App\Domains\Package\Contracts\Interfaces\PackageAccessResolverInterface;
use App\Domains\Security\Actions\BuildFindingsQueryAction;
use App\Domains\Security\Actions\BuildSecurityStatsAction;
use App\Domains\Security\Actions\CollectRelevantVersionUuidsAction;
use App\Domains\Security\Actions\ListMalwarePackagesAction;
use App\Domains\Security\Actions\ListSecurityDismissalsAction;
use App\Domains\Security\Actions\ListSecurityRemediesAction;
use App\Domains\Security\Contracts\Data\AdvisorySyncStatusData;
use App\Domains\Security\Contracts\Data\PackageSecuritySummaryData;
use App\Domains\Security\Contracts\Enums\AdvisorySeverity;
use App\Domains\Security\Contracts\Enums\DismissalReason;
use App\Http\Controllers\Controller;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class SecurityOverviewController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        protected CollectRelevantVersionUuidsAction $collectRelevantVersionUuidsAction,
        protected BuildSecurityStatsAction $buildSecurityStatsAction,
        protected BuildFindingsQueryAction $buildFindingsQueryAction,
        protected ListSecurityRemediesAction $listSecurityRemediesAction,
        protected ListSecurityDismissalsAction $listSecurityDismissalsAction,
        protected ListMalwarePackagesAction $listMalwarePackagesAction,
        protected PackageAccessResolverInterface $packageAccessResolver,
    ) {}

    public function index(Request $request, Organization $organization): Response
    {
        $this->authorize('view', $organization);

        $severity = $request->enum('severity', AdvisorySeverity::class);
        $show = in_array($request->query('show'), ['all', 'dismissed'], true) ? $request->query('show') : '';
        $sourceFilter = in_array($request->query('source'), ['own', 'mirror'], true) ? $request->query('source') : '';

        $relevantVersionUuids = $this->collectRelevantVersionUuidsAction->handle(
            $organization,
            $this->packageAccessResolver->visiblePackagesQuery($request->user(), $organization),
            forAdvisoryJoin: true,
        );

        $stats = fn () => $this->buildSecurityStatsAction->handle($organization, $relevantVersionUuids);

        $packageSummaries = function () use ($organization, $relevantVersionUuids, $severity, $sourceFilter, $show) {
            if ($show === 'dismissed') {
                return [];
            }

            $remedies = $this->listSecurityRemediesAction->handle(
                $organization,
                $relevantVersionUuids,
                $severity ? fn (QueryBuilder $query) => $query->where('security_advisories.severity', $severity->value) : null,
            );

            return DB::query()
                ->fromSub($this->buildFindingsQueryAction->handle($organization, $relevantVersionUuids), 'findings')
                ->join('packages', 'findings.package_uuid', '=', 'packages.uuid')
                ->leftJoin('mirrors', 'packages.mirror_uuid', '=', 'mirrors.uuid')
                ->when($severity?->value, fn ($q, string $severity) => $q->where('findings.severity', $severity))
                ->when($show !== 'all', fn ($q) => $q->where('findings.is_affected', 1))
                ->when($sourceFilter === 'own', fn ($q) => $q->whereNull('packages.mirror_uuid'))
                ->when($sourceFilter === 'mirror', fn ($q) => $q->whereNotNull('packages.mirror_uuid'))
                ->select([
                    'packages.uuid as package_uuid',
                    'packages.name as package_name',
                    'mirrors.name as mirror_name',
                    DB::raw('SUM(findings.is_affected) as total_count'),
                    DB::raw("SUM(CASE WHEN findings.severity = 'critical' THEN findings.is_affected ELSE 0 END) as critical_count"),
                    DB::raw("SUM(CASE WHEN findings.severity = 'high' THEN findings.is_affected ELSE 0 END) as high_count"),
                    DB::raw("SUM(CASE WHEN findings.severity = 'medium' THEN findings.is_affected ELSE 0 END) as medium_count"),
                    DB::raw("SUM(CASE WHEN findings.severity = 'low' THEN findings.is_affected ELSE 0 END) as low_count"),
                    DB::raw("SUM(CASE WHEN findings.severity = 'unknown' THEN findings.is_affected ELSE 0 END) as unknown_count"),
                    DB::raw('SUM(1 - findings.is_affected) as other_count'),
                ])
                ->groupBy('packages.uuid', 'packages.name', 'mirrors.name')
                ->orderByRaw("SUM(CASE WHEN findings.severity = 'critical' THEN findings.is_affected ELSE 0 END) DESC")
                ->orderByRaw('SUM(findings.is_affected) DESC')
                ->orderBy('packages.name')
                ->get()
                ->map(fn (object $row) => new PackageSecuritySummaryData(
                    packageUuid: $row->package_uuid,
                    packageName: $row->package_name,
                    criticalCount: (int) $row->critical_count,
                    highCount: (int) $row->high_count,
                    mediumCount: (int) $row->medium_count,
                    lowCount: (int) $row->low_count,
                    unknownCount: (int) $row->unknown_count,
                    totalCount: (int) $row->total_count,
                    otherCount: (int) $row->other_count,
                    remedies: $remedies->get($row->package_uuid, []),
                    mirrorName: $row->mirror_name,
                ));
        };

        return Inertia::render('organizations/security/index', [
            'organization' => OrganizationData::fromModel($organization),
            'stats' => $stats,
            'packages' => $packageSummaries,
            'malwarePackages' => fn () => $this->listMalwarePackagesAction->handle(
                $this->packageAccessResolver->visiblePackagesQuery($request->user(), $organization),
            ),
            'filters' => [
                'severity' => $severity->value ?? '',
                'show' => $show,
                'source' => $sourceFilter,
            ],
            'dismissals' => fn () => $this->listSecurityDismissalsAction->handle(
                $this->packageAccessResolver->visiblePackagesQuery($request->user(), $organization)
                    ->when($sourceFilter === 'own', fn (Builder $query) => $query->whereNull('packages.mirror_uuid'))
                    ->when($sourceFilter === 'mirror', fn (Builder $query) => $query->whereNotNull('packages.mirror_uuid')),
                $severity,
            ),
            'dismissalReasons' => DismissalReason::options(),
            'canDismiss' => $request->user()?->can('managePackages', $organization) ?? false,
            'hasMirrors' => fn () => $organization->mirrors()->exists(),
            'advisorySyncStatus' => fn () => AdvisorySyncStatusData::current(),
        ]);
    }
}
