<?php

namespace App\Domains\Project\Contracts\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Installed packages with a problem, by the most severe advisory of each.
 */
#[TypeScript]
class ProjectProblemCountsData extends Data
{
    public function __construct(
        public int $total = 0,
        public int $updatable = 0,
        public int $malware = 0,
        public int $critical = 0,
        public int $high = 0,
        public int $medium = 0,
        public int $low = 0,
        public int $unknown = 0,
    ) {}
}
