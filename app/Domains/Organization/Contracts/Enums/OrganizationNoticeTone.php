<?php

namespace App\Domains\Organization\Contracts\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
enum OrganizationNoticeTone: string
{
    case Info = 'info';
    case Warning = 'warning';
    case Danger = 'danger';
}
