<?php

namespace App\Domains\Package\Exceptions;

use RuntimeException;

/**
 * A change would remove packages that the requester may not see.
 */
class HiddenPackagesException extends RuntimeException
{
    public static function wouldRemove(): self
    {
        return new self("These package paths would remove packages you can't access.");
    }
}
