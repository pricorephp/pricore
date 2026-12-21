<?php

namespace App\Domains\Security\Contracts\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class SecurityStatsData extends Data
{
    /**
     * @param  int  $otherCount  Findings that need no action, which the other counts leave out
     */
    public function __construct(
        public int $affectedPackages,
        public int $totalVulnerabilities,
        public int $criticalCount,
        public int $highCount,
        public int $mediumCount,
        public int $lowCount,
        public int $unknownCount,
        public int $otherCount,
    ) {}
}
