<?php

namespace App\Domains\Security\Contracts\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What an advisory match means for whoever installs the version.
 */
#[TypeScript]
enum AdvisoryExposure: string
{
    /** The version itself is vulnerable, or it allows no fixed version of a dependency. */
    case Affected = 'affected';

    /** It allows dependency versions past the affected ones, so updating is usually enough. */
    case Avoidable = 'avoidable';

    /** Only a development dependency, which is not installed along with the package. */
    case Development = 'development';

    public function label(): string
    {
        return match ($this) {
            self::Affected => 'Action required',
            self::Avoidable => 'Avoidable',
            self::Development => 'Development only',
        };
    }

    public function isAffected(): bool
    {
        return $this === self::Affected;
    }
}
