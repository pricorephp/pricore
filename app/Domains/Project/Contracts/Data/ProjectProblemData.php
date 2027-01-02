<?php

namespace App\Domains\Project\Contracts\Data;

use App\Domains\Project\Contracts\Enums\PackageResolution;
use App\Domains\Security\Contracts\Enums\AdvisorySeverity;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * An installed package with vulnerabilities or malware, and what to do about it.
 */
#[TypeScript]
class ProjectProblemData extends Data
{
    /**
     * @param  array<int, string|null>  $dependencyPath  Null for a package the viewer has no access to
     * @param  array<int, ProjectAdvisoryData>  $advisories
     * @param  array<int, PackageBlockerData>  $blockers
     */
    public function __construct(
        public string $uuid,
        public string $name,
        public string $version,
        public bool $isDev,
        public array $dependencyPath,
        /** Null for malware without advisories */
        public ?AdvisorySeverity $severity,
        public array $advisories,
        public ?string $malwareUrl,
        public ?PackageResolution $resolution,
        public ?string $fixedIn,
        public bool $isMajorUpdate,
        /** What composer.json requires, when that is what holds the package back */
        public ?string $projectConstraint,
        /** Other packages that hold it back */
        public array $blockers,
        public ?string $abandoned,
        public ?string $command,
    ) {}
}
