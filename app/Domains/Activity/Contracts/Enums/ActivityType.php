<?php

namespace App\Domains\Activity\Contracts\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
enum ActivityType: string
{
    case RepositoryAdded = 'repository.added';
    case RepositoryRemoved = 'repository.removed';
    case RepositorySynced = 'repository.synced';
    case RepositorySyncFailed = 'repository.sync_failed';
    case PackageCreated = 'package.created';
    case PackageRemoved = 'package.removed';
    case PackageVersionUploaded = 'package.version_uploaded';
    case MemberAdded = 'member.added';
    case MemberRemoved = 'member.removed';
    case MemberRoleChanged = 'member.role_changed';
    case InvitationSent = 'invitation.sent';
    case TokenCreated = 'token.created';
    case TokenUpdated = 'token.updated';
    case TokenRevoked = 'token.revoked';
    case SshKeyGenerated = 'ssh_key.generated';
    case SshKeyDeleted = 'ssh_key.deleted';
    case MirrorAdded = 'mirror.added';
    case MirrorRemoved = 'mirror.removed';
    case MirrorSynced = 'mirror.synced';
    case MirrorSyncFailed = 'mirror.sync_failed';
    case ProjectAdded = 'project.added';
    case ProjectRemoved = 'project.removed';
    case VulnerabilitiesDetected = 'security.vulnerabilities_detected';
    case AnonymousAccessEnabled = 'settings.anonymous_access_enabled';
    case AnonymousAccessDisabled = 'settings.anonymous_access_disabled';

    public function label(): string
    {
        return match ($this) {
            self::RepositoryAdded => 'Repository added',
            self::RepositoryRemoved => 'Repository removed',
            self::RepositorySynced => 'Repository synced',
            self::RepositorySyncFailed => 'Sync failed',
            self::PackageCreated => 'Package created',
            self::PackageRemoved => 'Package removed',
            self::PackageVersionUploaded => 'Version uploaded',
            self::MemberAdded => 'Member joined',
            self::MemberRemoved => 'Member removed',
            self::MemberRoleChanged => 'Role changed',
            self::InvitationSent => 'Invitation sent',
            self::TokenCreated => 'Token created',
            self::TokenUpdated => 'Token updated',
            self::TokenRevoked => 'Token revoked',
            self::SshKeyGenerated => 'SSH key generated',
            self::SshKeyDeleted => 'SSH key deleted',
            self::MirrorAdded => 'Mirror added',
            self::MirrorRemoved => 'Mirror removed',
            self::MirrorSynced => 'Mirror synced',
            self::MirrorSyncFailed => 'Mirror sync failed',
            self::ProjectAdded => 'Project added',
            self::ProjectRemoved => 'Project removed',
            self::VulnerabilitiesDetected => 'Vulnerabilities detected',
            self::AnonymousAccessEnabled => 'Anonymous access enabled',
            self::AnonymousAccessDisabled => 'Anonymous access disabled',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::RepositoryAdded => 'git-branch-plus',
            self::RepositoryRemoved => 'git-branch',
            self::RepositorySynced => 'refresh-cw',
            self::RepositorySyncFailed => 'alert-circle',
            self::PackageCreated => 'package-plus',
            self::PackageRemoved => 'package-minus',
            self::PackageVersionUploaded => 'upload',
            self::MemberAdded => 'user-plus',
            self::MemberRemoved => 'user-minus',
            self::MemberRoleChanged => 'shield',
            self::InvitationSent => 'mail',
            self::TokenCreated => 'key-round',
            self::TokenUpdated => 'key-round',
            self::TokenRevoked => 'key-round',
            self::SshKeyGenerated => 'key-round',
            self::SshKeyDeleted => 'key-round',
            self::MirrorAdded => 'copy',
            self::MirrorRemoved => 'copy',
            self::MirrorSynced => 'refresh-cw',
            self::MirrorSyncFailed => 'alert-circle',
            self::ProjectAdded => 'app-window',
            self::ProjectRemoved => 'app-window',
            self::VulnerabilitiesDetected => 'shield-alert',
            self::AnonymousAccessEnabled => 'globe',
            self::AnonymousAccessDisabled => 'lock',
        };
    }

    public function category(): string
    {
        return match ($this) {
            self::RepositoryAdded, self::RepositoryRemoved, self::RepositorySynced, self::RepositorySyncFailed => 'repository',
            self::PackageCreated, self::PackageRemoved, self::PackageVersionUploaded => 'package',
            self::MemberAdded, self::MemberRemoved, self::MemberRoleChanged, self::InvitationSent => 'member',
            self::TokenCreated, self::TokenUpdated, self::TokenRevoked => 'token',
            self::SshKeyGenerated, self::SshKeyDeleted, self::AnonymousAccessEnabled, self::AnonymousAccessDisabled => 'settings',
            self::MirrorAdded, self::MirrorRemoved, self::MirrorSynced, self::MirrorSyncFailed => 'mirror',
            self::ProjectAdded, self::ProjectRemoved => 'project',
            self::VulnerabilitiesDetected => 'security',
        };
    }
}
