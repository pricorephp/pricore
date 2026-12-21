<?php

namespace App\Domains\Organization\Contracts\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class OrganizationSettingsNavigationItemData extends Data
{
    public function __construct(
        public string $group,
        public string $title,
        public string $href,
        public string $icon,
        public ?string $badge = null,
    ) {}
}
