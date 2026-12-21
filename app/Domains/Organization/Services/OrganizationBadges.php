<?php

namespace App\Domains\Organization\Services;

use App\Models\Organization;
use App\Models\User;
use Closure;
use Illuminate\Container\Attributes\Singleton;

/**
 * A short label that installed packages show next to an organization's name.
 */
#[Singleton]
class OrganizationBadges
{
    /** @var array<int, Closure(Organization, User): ?string> */
    protected array $resolvers = [];

    /**
     * @param  Closure(Organization, User): ?string  $resolver  Returns null when the organization has no badge
     */
    public function add(Closure $resolver): void
    {
        $this->resolvers[] = $resolver;
    }

    /**
     * The first badge a resolver returns.
     */
    public function for(Organization $organization, User $user): ?string
    {
        foreach ($this->resolvers as $resolver) {
            $badge = $resolver($organization, $user);

            if ($badge !== null && $badge !== '') {
                return $badge;
            }
        }

        return null;
    }
}
