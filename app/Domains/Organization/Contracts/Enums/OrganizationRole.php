<?php

namespace App\Domains\Organization\Contracts\Enums;

enum OrganizationRole: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Member = 'member';
    case Viewer = 'viewer';

    public function label(): string
    {
        return match ($this) {
            self::Owner => 'Owner',
            self::Admin => 'Admin',
            self::Member => 'Member',
            self::Viewer => 'Viewer',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::Owner->value => self::Owner->label(),
            self::Admin->value => self::Admin->label(),
            self::Member->value => self::Member->label(),
            self::Viewer->value => self::Viewer->label(),
        ];
    }

    /**
     * Roles that can be assigned to members (excludes Owner).
     *
     * @return array<string, string>
     */
    public static function assignableOptions(): array
    {
        return [
            self::Admin->value => self::Admin->label(),
            self::Member->value => self::Member->label(),
            self::Viewer->value => self::Viewer->label(),
        ];
    }

    /**
     * @return array<int, self>
     */
    public static function assignableRoles(): array
    {
        return [self::Admin, self::Member, self::Viewer];
    }

    public function isOwner(): bool
    {
        return $this === self::Owner;
    }

    public function isAdmin(): bool
    {
        return $this === self::Admin;
    }

    /**
     * Viewers can see the organization and install its packages, but tokens
     * can never write or delete anything in it on their behalf.
     */
    public function isReadOnly(): bool
    {
        return $this === self::Viewer;
    }

    public function canManageSettings(): bool
    {
        return $this === self::Owner || $this === self::Admin;
    }
}
