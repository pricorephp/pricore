<?php

namespace App\Domains\Activity\Contracts\Enums;

enum SecurityEventType: string
{
    case AccessTokenFirstUsed = 'access_token.first_used';
    case AccessTokenScopesChanged = 'access_token.scopes_changed';
    case OrganizationSettingsChanged = 'organization.settings_changed';
    case SshKeyAdded = 'ssh_key.added';
    case SshKeyRemoved = 'ssh_key.removed';
    case PackageVersionUploaded = 'package_version.uploaded';
    case PackageVersionDeleted = 'package_version.deleted';
    case PackageDeleted = 'package.deleted';
    case VulnerabilitiesDismissed = 'vulnerabilities.dismissed';
    case VulnerabilitiesRestored = 'vulnerabilities.restored';

    public function label(): string
    {
        return match ($this) {
            self::AccessTokenFirstUsed => 'Access token first used',
            self::AccessTokenScopesChanged => 'Access token scopes changed',
            self::OrganizationSettingsChanged => 'Organization settings changed',
            self::SshKeyAdded => 'SSH key added',
            self::SshKeyRemoved => 'SSH key removed',
            self::PackageVersionUploaded => 'Package version uploaded',
            self::PackageVersionDeleted => 'Package version deleted',
            self::PackageDeleted => 'Package deleted',
            self::VulnerabilitiesDismissed => 'Vulnerabilities dismissed',
            self::VulnerabilitiesRestored => 'Dismissed vulnerabilities restored',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $type) {
            $options[$type->value] = $type->label();
        }

        return $options;
    }
}
