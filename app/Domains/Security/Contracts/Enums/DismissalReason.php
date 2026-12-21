<?php

namespace App\Domains\Security\Contracts\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
enum DismissalReason: string
{
    case NotAffected = 'not_affected';
    case AcceptedRisk = 'accepted_risk';
    case FixPlanned = 'fix_planned';

    public function label(): string
    {
        return match ($this) {
            self::NotAffected => 'Not affected',
            self::AcceptedRisk => 'Risk accepted',
            self::FixPlanned => 'Fix planned',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return array_column(array_map(fn (self $reason) => [$reason->value, $reason->label()], self::cases()), 1, 0);
    }
}
