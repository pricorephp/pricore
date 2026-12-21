<?php

namespace Tests\Fakes;

use App\Domains\Package\Contracts\Interfaces\PackageAccessResolverInterface;
use App\Models\AccessToken;
use App\Models\Organization;
use App\Models\Package;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Hides the packages with the given names from every actor, and records the
 * actors it was asked about.
 */
class FakePackageAccessResolver implements PackageAccessResolverInterface
{
    /** @var array<int, User|AccessToken|null> */
    public array $actors = [];

    /**
     * @param  array<int, string>  $hiddenPackageNames
     */
    public function __construct(public array $hiddenPackageNames) {}

    public static function hiding(string ...$hiddenPackageNames): self
    {
        $fakePackageAccessResolver = new self(array_values($hiddenPackageNames));

        app()->instance(PackageAccessResolverInterface::class, $fakePackageAccessResolver);

        return $fakePackageAccessResolver;
    }

    public function visiblePackagesQuery(User|AccessToken|null $actor, Organization $organization): Builder
    {
        $this->actors[] = $actor;

        return Package::query()
            ->where('packages.organization_uuid', $organization->uuid)
            ->whereNotIn('packages.name', $this->hiddenPackageNames);
    }

    public function canAccess(User|AccessToken|null $actor, Package $package): bool
    {
        $this->actors[] = $actor;

        return ! in_array($package->name, $this->hiddenPackageNames, true);
    }
}
