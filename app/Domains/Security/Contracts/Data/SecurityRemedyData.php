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
     * @param  array<int, string>  $versions  Of the package that is affected
     */
    public function __construct(
        public ?string $dependencyName,
        public ?string $fixedIn,
        public int $advisoryCount,
        public AdvisorySeverity $highestSeverity,
        public array $versions,
    ) {}
}
