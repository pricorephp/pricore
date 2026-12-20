<?php

namespace App\Domains\Security\Actions;

use App\Models\Package;
use App\Models\PackageVersion;

class MatchAdvisoriesForPackageAction
{
    public function __construct(
        protected MatchAdvisoriesForPackageVersionAction $matchAdvisoriesForPackageVersionAction,
    ) {}

    /**
     * Scan all versions of a package for advisory matches.
     *
     * @return array<string, int> Number of new matches created, keyed by package version uuid
     */
    public function handle(Package $package): array
    {
        return $package->versions
            ->mapWithKeys(fn (PackageVersion $packageVersion) => [
                $packageVersion->uuid => $this->matchAdvisoriesForPackageVersionAction->handle($packageVersion),
            ])
            ->filter()
            ->all();
    }
}
