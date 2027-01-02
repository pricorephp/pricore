<?php

namespace App\Domains\Project\Contracts\Data;

use App\Domains\Security\Contracts\Enums\AdvisorySeverity;
use App\Models\SecurityAdvisory;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class ProjectAdvisoryData extends Data
{
    public function __construct(
        public string $uuid,
        public string $title,
        public ?string $link,
        public ?string $cve,
        public AdvisorySeverity $severity,
    ) {}

    public static function fromModel(SecurityAdvisory $advisory): self
    {
        return new self(
            uuid: $advisory->uuid,
            title: $advisory->title,
            link: $advisory->link,
            cve: $advisory->cve,
            severity: $advisory->severity,
        );
    }
}
