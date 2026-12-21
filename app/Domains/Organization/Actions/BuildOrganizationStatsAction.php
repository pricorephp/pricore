<?php

namespace App\Domains\Organization\Actions;

use App\Domains\Organization\Contracts\Data\OrganizationStatsData;
use App\Domains\Package\Contracts\Interfaces\PackageAccessResolverInterface;
use App\Models\AccessToken;
use App\Models\Organization;
use App\Models\User;

class BuildOrganizationStatsAction
{
    public function __construct(
        protected BuildOrganizationDownloadStatsAction $downloadStats,
        protected PackageAccessResolverInterface $packageAccessResolver,
    ) {}

    public function handle(Organization $organization, User|AccessToken|null $actor, int $repositoriesCount): OrganizationStatsData
    {
        $downloads = $this->downloadStats->handle($organization, $actor);

        return new OrganizationStatsData(
            packagesCount: $this->packageAccessResolver->visiblePackagesQuery($actor, $organization)->count(),
            repositoriesCount: $repositoriesCount,
            tokensCount: $organization->accessTokens()->count(),
            membersCount: $organization->members()->count(),
            totalDownloads: $downloads['totalDownloads'],
            dailyDownloads: $downloads['dailyDownloads'],
        );
    }
}
