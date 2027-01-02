<?php

namespace App\Domains\Project\Contracts\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class ProjectPackageData extends Data
{
    /**
     * @param  array<int, string|null>  $dependencyPath  Null for a package the viewer has no access to
     */
    public function __construct(
        public string $name,
        public string $version,
        public bool $isDev,
        /** What composer.json requires, null for an indirect dependency */
        public ?string $constraint,
        public array $dependencyPath,
        public bool $hasProblem,
        /** The package in Pricore, null when it isn't there */
        public ?string $packageUuid,
        /** Whether the organization publishes the package itself */
        public bool $isOwn,
        /** The newest stable version, for the organization's own packages */
        public ?string $latestVersion,
        public bool $isBehind,
    ) {}
}
