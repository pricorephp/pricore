<?php

namespace App\Domains\Project\Contracts\Data;

use App\Domains\Project\Contracts\Enums\PackageResolution;

readonly class PackageResolutionData
{
    /**
     * @param  array<int, array{name: string, constraint: string, as?: string}>  $blockers
     */
    public function __construct(
        public PackageResolution $resolution,
        public ?string $fixedIn = null,
        public array $blockers = [],
    ) {}
}
