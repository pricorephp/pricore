<?php

namespace App\Domains\Security\Contracts\Data;

use App\Domains\Security\Contracts\Enums\AdvisorySeverity;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class RemedyAdvisoryData extends Data
{
    public function __construct(
        public string $uuid,
        public string $title,
        public ?string $cve,
        public AdvisorySeverity $severity,
    ) {}
}
