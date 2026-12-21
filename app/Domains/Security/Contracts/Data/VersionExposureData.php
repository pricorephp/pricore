<?php

namespace App\Domains\Security\Contracts\Data;

use Spatie\LaravelData\Data;

class VersionExposureData extends Data
{
    /**
     * @param  array<int, string>  $fixedVersions  The first fixed version of each release line, as far as advisories tell
     */
    public function __construct(
        public bool $isAvoidable,
        public array $fixedVersions,
    ) {}
}
