<?php

namespace App\Domains\Package\Actions;

use App\Domains\Organization\Contracts\Data\DailyDownloadData;
use App\Domains\Package\Contracts\Data\VersionDailyDownloadData;
use App\Models\Package;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class BuildVersionDownloadStatsAction
{
    /**
     * @return array<int, VersionDailyDownloadData>
     */
    public function handle(Package $package): array
    {
        $startDate = Carbon::now()->subDays(29)->startOfDay();
        $rows = $package->downloads()
            ->where('downloaded_at', '>=', $startDate)
            ->select(
                DB::raw('DATE(downloaded_at) as date'),
                'version',
                DB::raw('COUNT(*) as downloads'),
            )
            ->groupBy('date', 'version')
            ->get();

        $topVersions = $rows
            ->groupBy('version')
            ->map(fn ($versionRows) => $versionRows->sum('downloads'))
            ->sortDesc()
            ->take(5)
            ->keys()
            ->all();

        $hasOther = $rows->contains(fn ($row) => ! in_array($row->version, $topVersions));

        $versionDailyMap = [];
        foreach ($rows as $row) {
            $version = in_array($row->version, $topVersions) ? $row->version : 'Other';
            $date = (string) $row->getAttribute('date');
            $versionDailyMap[$version][$date] = ($versionDailyMap[$version][$date] ?? 0) + (int) $row->getAttribute('downloads');
        }

        $orderedVersions = array_values(array_filter($topVersions, fn ($v) => isset($versionDailyMap[$v])));
        if ($hasOther) {
            $orderedVersions[] = 'Other';
        }

        $versionDailyDownloads = [];
        foreach ($orderedVersions as $version) {
            $dailyData = [];
            for ($i = 29; $i >= 0; $i--) {
                $date = Carbon::now()->subDays($i)->format('Y-m-d');
                $dailyData[] = new DailyDownloadData(
                    date: $date,
                    downloads: $versionDailyMap[$version][$date] ?? 0,
                );
            }
            $versionDailyDownloads[] = new VersionDailyDownloadData(
                version: $version,
                dailyDownloads: $dailyData,
            );
        }

        return $versionDailyDownloads;
    }
}
