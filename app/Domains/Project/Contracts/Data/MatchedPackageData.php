<?php

namespace App\Domains\Project\Contracts\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class MatchedPackageData extends Data
{
    public function __construct(
        public string $name,
        public string $version,
    ) {}
}
