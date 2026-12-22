<?php

namespace App\Domains\Project\Actions;

use Composer\Semver\Comparator;
use Composer\Semver\VersionParser;
use UnexpectedValueException;

class IsVersionBehindAction
{
    /**
     * A branch such as dev-main has no place in the order of versions.
     */
    public function handle(string $normalizedVersion, ?string $latestVersion): bool
    {
        if ($latestVersion === null || str_starts_with($normalizedVersion, 'dev-')) {
            return false;
        }

        try {
            return Comparator::lessThan($normalizedVersion, (new VersionParser)->normalize($latestVersion));
        } catch (UnexpectedValueException) {
            return false;
        }
    }
}
