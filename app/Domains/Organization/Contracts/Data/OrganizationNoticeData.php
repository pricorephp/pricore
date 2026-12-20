<?php

namespace App\Domains\Organization\Contracts\Data;

use App\Domains\Organization\Contracts\Enums\OrganizationNoticeTone;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class OrganizationNoticeData extends Data
{
    public function __construct(
        public string $message,
        public OrganizationNoticeTone $tone = OrganizationNoticeTone::Info,
        public ?string $actionLabel = null,
        public ?string $actionUrl = null,
    ) {}
}
