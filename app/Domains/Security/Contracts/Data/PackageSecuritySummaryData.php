<?php

namespace App\Domains\Security\Contracts\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class PackageSecuritySummaryData extends Data
{
    /**
     * @param  array<int, SecurityRemedyData>  $remedies
     */
    public function __construct(
        public string $packageUuid,
        public string $packageName,
        public int $criticalCount,
        public int $highCount,
        public int $mediumCount,
        public int $lowCount,
        public int $unknownCount,
        public int $totalCount,
        public int $otherCount,
        public array $remedies = [],
        public ?string $mirrorName = null,
    ) {}
}
