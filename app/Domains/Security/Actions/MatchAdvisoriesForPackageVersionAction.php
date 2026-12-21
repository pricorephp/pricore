<?php

namespace App\Domains\Security\Actions;

use App\Models\PackageVersion;

class MatchAdvisoriesForPackageVersionAction
{
    public function __construct(
        protected MatchAdvisoriesForPackageAction $matchAdvisoriesForPackageAction,
    ) {}

    public function handle(PackageVersion $packageVersion): int
    {
        $counts = $this->matchAdvisoriesForPackageAction->handle($packageVersion->package, versionUuid: $packageVersion->uuid);

        return $counts[$packageVersion->uuid] ?? 0;
    }
}
