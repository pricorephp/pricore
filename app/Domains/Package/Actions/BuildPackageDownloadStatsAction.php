<?php

namespace App\Domains\Package\Actions;

use App\Domains\Organization\Contracts\Data\DailyDownloadData;
use App\Domains\Package\Contracts\Data\PackageDownloadStatsData;
use App\Models\Package;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class BuildPackageDownloadStatsAction
{
    public function handle(Package $package): PackageDownloadStatsData
    {
        $startDate = Carbon::now()->subDays(29)->startOfDay();
        $previousPeriodStart = Carbon::now()->subDays(59)->startOfDay();
        $previousPeriodEnd = Carbon::now()->subDays(30)->endOfDay();

        $dailyCounts = $package->downloads()
            ->where('downloaded_at', '>=', $startDate)
            ->select(DB::raw('DATE(downloaded_at) as date'), DB::raw('COUNT(*) as downloads'))
            ->groupBy('date')
            ->orderBy('date')
            ->pluck('downloads', 'date');

        $dailyDownloads = [];
        $currentPeriodDownloads = 0;
        for ($i = 29; $i >= 0; $i--) {
            $date = Carbon::now()->subDays($i)->format('Y-m-d');
            $count = (int) ($dailyCounts[$date] ?? 0);
            $currentPeriodDownloads += $count;
            $dailyDownloads[] = new DailyDownloadData(
                date: $date,
                downloads: $count,
            );
        }

        $previousPeriodDownloads = (int) $package->downloads()
            ->whereBetween('downloaded_at', [$previousPeriodStart, $previousPeriodEnd])
            ->count();

        return new PackageDownloadStatsData(
            totalDownloads: $package->downloads()->count(),
            currentPeriodDownloads: $currentPeriodDownloads,
            previousPeriodDownloads: $previousPeriodDownloads,
            dailyDownloads: $dailyDownloads,
        );
    }
}
