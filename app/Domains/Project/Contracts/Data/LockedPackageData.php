<?php

namespace App\Domains\Project\Contracts\Data;

readonly class LockedPackageData
{
    /**
     * @param  array<int, string>  $dependencyPath  From the package the project requires to the one that requires this one
     * @param  array<int, array{name: string, constraint: string, as?: string}>  $requirements  Installed packages this one requires; `as` is the required name when another package replaces it
     * @param  string|null  $abandoned  The suggested replacement, or empty when the package has none
     */
    public function __construct(
        public string $name,
        public string $version,
        public string $normalizedVersion,
        public bool $isDev,
        public ?string $rootConstraint,
        public bool $isRootDev,
        public array $dependencyPath,
        public array $requirements,
        public ?string $abandoned,
    ) {}
}
