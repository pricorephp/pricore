<?php

namespace App\Domains\Organization\Services;

use App\Domains\Organization\Contracts\Data\OrganizationSettingsNavigationItemData;
use App\Models\Organization;
use App\Models\User;
use Closure;
use Illuminate\Container\Attributes\Singleton;

/**
 * Extra pages that installed packages add to the organization settings sidebar.
 */
#[Singleton]
class OrganizationSettingsNavigation
{
    /** @var array<int, array{group: string, title: string, path: string, icon: string, visible: (Closure(Organization, User): bool)|null, badge: (Closure(Organization, User): ?string)|null}> */
    protected array $items = [];

    /**
     * @param  string  $group  The sidebar group, such as "Organization" or "Security"; a new label adds a group
     * @param  string  $path  Relative to /organizations/{slug}/settings/
     * @param  string  $icon  A lucide icon name, such as "credit-card"
     * @param  (Closure(Organization, User): bool)|null  $visible
     * @param  (Closure(Organization, User): ?string)|null  $badge  A short label shown next to the title, or null for none
     */
    public function add(string $group, string $title, string $path, string $icon, ?Closure $visible = null, ?Closure $badge = null): void
    {
        $this->items[] = [
            'group' => $group,
            'title' => $title,
            'path' => trim($path, '/'),
            'icon' => $icon,
            'visible' => $visible,
            'badge' => $badge,
        ];
    }

    public function isEmpty(): bool
    {
        return $this->items === [];
    }

    /**
     * @return array<int, OrganizationSettingsNavigationItemData>
     */
    public function visibleFor(Organization $organization, User $user): array
    {
        $visibleItems = [];

        foreach ($this->items as $item) {
            if ($item['visible'] !== null && ! ($item['visible'])($organization, $user)) {
                continue;
            }

            $visibleItems[] = new OrganizationSettingsNavigationItemData(
                group: $item['group'],
                title: $item['title'],
                href: "/organizations/{$organization->slug}/settings/{$item['path']}",
                icon: $item['icon'],
                badge: $item['badge'] !== null ? ($item['badge'])($organization, $user) : null,
            );
        }

        return $visibleItems;
    }
}
