<?php

namespace App\Domains\Search\Contracts\Data;

use App\Models\Organization;
use App\Models\Project;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class SearchProjectData extends Data
{
    public function __construct(
        public string $uuid,
        public string $name,
        public string $organizationSlug,
    ) {}

    public static function fromModel(Project $project, Organization $organization): self
    {
        return new self(
            uuid: $project->uuid,
            name: $project->name,
            organizationSlug: $organization->slug,
        );
    }
}
