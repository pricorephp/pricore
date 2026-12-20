<?php

namespace App\Domains\Package\Contracts\Interfaces;

use App\Models\AccessToken;
use App\Models\Organization;
use App\Models\Package;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Decides which packages of an organization an actor may see. Every place that
 * shows, lists, counts, serves or downloads packages goes through it, so an
 * installed package can rebind it to narrow what each actor sees. A package an
 * actor may not see behaves as if it did not exist.
 */
interface PackageAccessResolverInterface
{
    /**
     * Packages of the organization that the actor may see. A null actor is an anonymous request.
     * Callers add their own joins, filters and selects, so narrow it with where
     * clauses on qualified columns (packages.uuid) rather than joins.
     *
     * @return Builder<Package>
     */
    public function visiblePackagesQuery(User|AccessToken|null $actor, Organization $organization): Builder;

    public function canAccess(User|AccessToken|null $actor, Package $package): bool;
}
