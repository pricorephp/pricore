<?php

namespace App\Domains\Organization\Actions;

use App\Domains\Organization\Contracts\Data\DailyDownloadData;
use App\Domains\Package\Contracts\Interfaces\PackageAccessResolverInterface;
use App\Models\AccessToken;
use App\Models\Organization;
use App\Models\PackageDownload;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class BuildOrganizationDownloadStatsAction
{
    public function __construct(
        protected PackageAccessResolverInterface $packageAccessResolver,
    ) {}

    /**
     * Counts downloads of the packages the actor can see, plus those of
     * deleted packages.
     *
     * @return array{totalDownloads: int, dailyDownloads: array<int, DailyDownloadData>}
     */
    public function handle(Organization $organization, User|AccessToken|null $actor): array
    {
        $startDate = Carbon::now()->subDays(29)->startOfDay();

        $downloadsQuery = fn (): Builder => PackageDownload::query()
            ->where('organization_uuid', $organization->uuid)
            ->where(fn (Builder $query) => $query
                ->whereNull('package_uuid')
                ->orWhereIn('package_uuid', $this->packageAccessResolver
                    ->visiblePackagesQuery($actor, $organization)
                    ->select('packages.uuid')));

        $dailyCounts = $downloadsQuery()
            ->where('downloaded_at', '>=', $startDate)
            ->select(DB::raw('DATE(downloaded_at) as date'), DB::raw('COUNT(*) as downloads'))
            ->groupBy('date')
            ->orderBy('date')
            ->pluck('downloads', 'date');

        $dailyDownloads = [];
        for ($i = 29; $i >= 0; $i--) {
            $date = Carbon::now()->subDays($i)->format('Y-m-d');
            $dailyDownloads[] = new DailyDownloadData(
                date: $date,
                downloads: (int) ($dailyCounts[$date] ?? 0),
            );
        }

        $totalDownloads = $downloadsQuery()->count();

        return [
            'totalDownloads' => $totalDownloads,
            'dailyDownloads' => $dailyDownloads,
        ];
    }
}
