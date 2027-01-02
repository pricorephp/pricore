<?php

namespace App\Domains\Project\Contracts\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class ProjectProblemsData extends Data
{
    /**
     * @param  array<int, ProjectProblemData>  $problems  Most severe first
     * @param  array<int, MatchedPackageData>  $uncheckable  Packages with advisories, installed at a version that can't be compared with them
     */
    public function __construct(
        public array $problems,
        /** Updates every package that has a fix within reach, when there are several */
        public ?string $updateAllCommand,
        public array $uncheckable,
    ) {}
}
