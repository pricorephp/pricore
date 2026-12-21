<?php

namespace App\Domains\Organization\Services;

use App\Domains\Organization\Contracts\Data\OrganizationNoticeData;
use App\Models\Organization;
use App\Models\User;
use Closure;
use Illuminate\Container\Attributes\Singleton;

/**
 * Notices that installed packages show above the pages of an organization.
 */
#[Singleton]
class OrganizationNotices
{
    /** @var array<int, Closure(Organization, User): ?OrganizationNoticeData> */
    protected array $resolvers = [];

    /**
     * @param  Closure(Organization, User): ?OrganizationNoticeData  $resolver  Returns null when there is nothing to show
     */
    public function add(Closure $resolver): void
    {
        $this->resolvers[] = $resolver;
    }

    public function isEmpty(): bool
    {
        return $this->resolvers === [];
    }

    /**
     * @return array<int, OrganizationNoticeData>
     */
    public function for(Organization $organization, User $user): array
    {
        $notices = [];

        foreach ($this->resolvers as $resolver) {
            $notice = $resolver($organization, $user);

            if ($notice !== null) {
                $notices[] = $notice;
            }
        }

        return $notices;
    }
}
