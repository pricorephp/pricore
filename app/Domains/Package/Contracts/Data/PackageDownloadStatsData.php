<?php

namespace App\Domains\Package\Contracts\Data;

use App\Domains\Organization\Contracts\Data\DailyDownloadData;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;
use Spatie\TypeScriptTransformer\Attributes\TypeScriptType;

#[TypeScript]
class PackageDownloadStatsData extends Data
{
    /**
     * @param  array<int, DailyDownloadData>  $dailyDownloads
     */
    public function __construct(
        public int $totalDownloads,
        public int $currentPeriodDownloads,
        public int $previousPeriodDownloads,
        #[TypeScriptType('array<'.DailyDownloadData::class.'>')]
        public array $dailyDownloads,
    ) {}
}
