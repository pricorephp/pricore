<?php

namespace App\Domains\Security\Contracts\Data;

use App\Domains\Security\Contracts\Enums\AdvisorySeverity;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What resolves the advisories for one dependency, or for the package itself.
 */
#[TypeScript]
class SecurityRemedyData extends Data
{
    /**
     * @param  array<int, RemedyAdvisoryData>  $advisories  The most severe first
     * @param  array<int, string>  $versions  Of the package that is affected
     */
    public function __construct(
        public string $packageName,
        public ?string $dependencyName,
        public ?string $fixedIn,
        public string $summary,
        public AdvisorySeverity $highestSeverity,
        public array $advisories,
        public array $versions,
    ) {}
}
