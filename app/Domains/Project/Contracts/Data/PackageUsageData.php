<?php

namespace App\Domains\Project\Contracts\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A project that has the package installed.
 */
#[TypeScript]
class PackageUsageData extends Data
{
    public function __construct(
        public string $projectUuid,
        public string $projectName,
        public string $version,
        public string $normalizedVersion,
        public bool $isDev,
        /** What the project's composer.json requires, null for an indirect dependency */
        public ?string $constraint,
        /** The direct dependency that brings the package in, if the viewer may see it */
        public ?string $via,
        /** Whether a newer stable version is available */
        public bool $isBehind,
    ) {}
}
