<?php

namespace App\Domains\Project\Contracts\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What it takes to get rid of the vulnerabilities in an installed package.
 */
#[TypeScript]
enum PackageResolution: string
{
    /** Every requirement allows a version that is not affected. */
    case Update = 'update';

    /** The project's own composer.json only allows affected versions. */
    case RaiseConstraint = 'raise_constraint';

    /** Another installed package only allows affected versions. */
    case Blocked = 'blocked';

    /** No fixed version is known. */
    case NoFix = 'no_fix';

    /** The version, such as dev-main, can't be compared with advisories. */
    case Unknown = 'unknown';

    public function label(): string
    {
        return match ($this) {
            self::Update => 'Update available',
            self::RaiseConstraint => 'Needs a new constraint',
            self::Blocked => 'Held back',
            self::NoFix => 'No fix known',
            self::Unknown => "Can't be checked",
        };
    }
}
