<?php

namespace App\Domains\Security\Http\Controllers;

use App\Domains\Organization\Contracts\Data\OrganizationData;
use App\Domains\Package\Contracts\Interfaces\PackageAccessResolverInterface;
use App\Domains\Security\Actions\BuildSecurityStatsAction;
use App\Domains\Security\Actions\CollectRelevantVersionUuidsAction;
use App\Domains\Security\Actions\ListMalwarePackagesAction;
use App\Domains\Security\Contracts\Data\AdvisorySyncStatusData;
use App\Domains\Security\Contracts\Data\PackageSecuritySummaryData;
use App\Domains\Security\Contracts\Enums\AdvisorySeverity;
use App\Http\Controllers\Controller;
use App\Models\Organization;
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
        protected ListMalwarePackagesAction $listMalwarePackagesAction,
        protected PackageAccessResolverInterface $packageAccessResolver,
    ) {}

    public function index(Request $request, Organization $organization): Response
    {
        $this->authorize('view', $organization);

        $severityFilter = $request->query('severity', '');
        $sourceFilter = in_array($request->query('source'), ['own', 'mirror'], true) ? $request->query('source') : '';

        $relevantVersionUuids = $this->collectRelevantVersionUuidsAction->handle(
            $organization,
            $this->packageAccessResolver->visiblePackagesQuery($request->user(), $organization),
            forAdvisoryJoin: true,
        );

        $stats = fn () => $this->buildSecurityStatsAction->handle($organization, $relevantVersionUuids);

        // Per-package summaries — only for latest versions
        $packageSummaries = fn () => DB::table('security_advisory_matches')
            ->joinSub($relevantVersionUuids, 'relevant_versions', 'relevant_versions.uuid', '=', 'security_advisory_matches.package_version_uuid')
            ->join('package_versions', 'security_advisory_matches.package_version_uuid', '=', 'package_versions.uuid')
            ->join('packages', 'package_versions.package_uuid', '=', 'packages.uuid')
            ->join('security_advisories', 'security_advisory_matches.security_advisory_uuid', '=', 'security_advisories.uuid')
            ->leftJoin('mirrors', 'packages.mirror_uuid', '=', 'mirrors.uuid')
            ->where('packages.organization_uuid', $organization->uuid)
            ->when($severityFilter && AdvisorySeverity::tryFrom($severityFilter), function ($q) use ($severityFilter) {
                $q->where('security_advisories.severity', $severityFilter);
            })
            ->when($sourceFilter === 'own', fn ($q) => $q->whereNull('packages.mirror_uuid'))
            ->when($sourceFilter === 'mirror', fn ($q) => $q->whereNotNull('packages.mirror_uuid'))
            ->select([
                'packages.uuid as package_uuid',
                'packages.name as package_name',
                'mirrors.name as mirror_name',
                DB::raw('COUNT(DISTINCT package_versions.uuid) as affected_version_count'),
                DB::raw('COUNT(*) as total_count'),
                DB::raw("SUM(CASE WHEN security_advisories.severity = 'critical' THEN 1 ELSE 0 END) as critical_count"),
                DB::raw("SUM(CASE WHEN security_advisories.severity = 'high' THEN 1 ELSE 0 END) as high_count"),
                DB::raw("SUM(CASE WHEN security_advisories.severity = 'medium' THEN 1 ELSE 0 END) as medium_count"),
                DB::raw("SUM(CASE WHEN security_advisories.severity = 'low' THEN 1 ELSE 0 END) as low_count"),
                DB::raw("SUM(CASE WHEN security_advisories.severity = 'unknown' THEN 1 ELSE 0 END) as unknown_count"),
            ])
            ->groupBy('packages.uuid', 'packages.name', 'mirrors.name')
            ->orderByRaw("SUM(CASE WHEN security_advisories.severity = 'critical' THEN 1 ELSE 0 END) DESC")
            ->orderByRaw('COUNT(*) DESC')
            ->get()
            ->map(fn (object $row) => new PackageSecuritySummaryData(
                packageUuid: $row->package_uuid,
                packageName: $row->package_name,
                affectedVersionCount: (int) $row->affected_version_count,
                criticalCount: (int) $row->critical_count,
                highCount: (int) $row->high_count,
                mediumCount: (int) $row->medium_count,
                lowCount: (int) $row->low_count,
                unknownCount: (int) $row->unknown_count,
                totalCount: (int) $row->total_count,
                mirrorName: $row->mirror_name,
            ));

        return Inertia::render('organizations/security/index', [
            'organization' => OrganizationData::fromModel($organization),
            'stats' => $stats,
            'packages' => $packageSummaries,
            'malwarePackages' => fn () => $this->listMalwarePackagesAction->handle(
                $this->packageAccessResolver->visiblePackagesQuery($request->user(), $organization),
            ),
            'filters' => [
                'severity' => $severityFilter,
                'source' => $sourceFilter,
            ],
            'hasMirrors' => fn () => $organization->mirrors()->exists(),
            'advisorySyncStatus' => fn () => AdvisorySyncStatusData::current(),
        ]);
    }
}
