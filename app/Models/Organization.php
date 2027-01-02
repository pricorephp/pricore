<?php

namespace App\Models;

use App\Domains\Activity\Actions\DispatchSecurityEventAction;
use App\Domains\Activity\Contracts\Enums\SecurityEventType;
use App\Models\Concerns\HasUuids;
use App\Models\Pivots\OrganizationUserPivot;
use Database\Factories\OrganizationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property string $uuid
 * @property string $name
 * @property string $slug
 * @property string $owner_uuid
 * @property Carbon|null $trial_ends_at
 * @property bool $security_audits_enabled
 * @property bool $security_notifications_enabled
 * @property bool $malware_blocking_enabled
 * @property bool $anonymous_access_enabled
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Collection<int, AccessToken> $accessTokens
 * @property-read int|null $access_tokens_count
 * @property-read OrganizationUserPivot|null $pivot
 * @property-read Collection<int, User> $members
 * @property-read int|null $members_count
 * @property-read User $owner
 * @property-read Collection<int, Package> $packages
 * @property-read int|null $packages_count
 * @property-read Collection<int, Repository> $repositories
 * @property-read int|null $repositories_count
 * @property-read Collection<int, OrganizationInvitation> $invitations
 * @property-read int|null $invitations_count
 * @property-read Collection<int, PackageDownload> $downloads
 * @property-read int|null $downloads_count
 * @property-read Collection<int, ActivityLog> $activityLogs
 * @property-read int|null $activity_logs_count
 * @property-read Collection<int, OrganizationSshKey> $sshKeys
 * @property-read int|null $ssh_keys_count
 * @property-read Collection<int, Mirror> $mirrors
 * @property-read int|null $mirrors_count
 *
 * @method static OrganizationFactory factory($count = null, $state = [])
 * @method static Builder<static>|Organization newModelQuery()
 * @method static Builder<static>|Organization newQuery()
 * @method static Builder<static>|Organization query()
 * @method static Builder<static>|Organization whereCreatedAt($value)
 * @method static Builder<static>|Organization whereName($value)
 * @method static Builder<static>|Organization whereOwnerUuid($value)
 * @method static Builder<static>|Organization whereSlug($value)
 * @method static Builder<static>|Organization whereUpdatedAt($value)
 * @method static Builder<static>|Organization whereUuid($value)
 *
 * @mixin \Eloquent
 */
class Organization extends Model
{
    /** @use HasFactory<OrganizationFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $guarded = ['uuid'];

    protected $attributes = [
        'security_audits_enabled' => true,
        'security_notifications_enabled' => true,
        'malware_blocking_enabled' => true,
        'anonymous_access_enabled' => false,
    ];

    /**
     * Settings whose changes are reported as a security event.
     *
     * @var array<int, string>
     */
    public const SECURITY_RELEVANT_SETTINGS = [
        'name',
        'slug',
        'anonymous_access_enabled',
        'security_audits_enabled',
        'security_notifications_enabled',
        'malware_blocking_enabled',
    ];

    protected static function booted(): void
    {
        static::updated(function (Organization $organization) {
            $changed = array_intersect(array_keys($organization->getChanges()), self::SECURITY_RELEVANT_SETTINGS);

            if ($changed === []) {
                return;
            }

            $before = [];
            $after = [];

            foreach ($changed as $attribute) {
                $before[$attribute] = $organization->getOriginal($attribute);
                $after[$attribute] = $organization->getAttribute($attribute);
            }

            app(DispatchSecurityEventAction::class)->handle(
                type: SecurityEventType::OrganizationSettingsChanged,
                organization: $organization,
                subject: $organization,
                changes: ['before' => $before, 'after' => $after],
            );
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'trial_ends_at' => 'datetime',
            'security_audits_enabled' => 'boolean',
            'security_notifications_enabled' => 'boolean',
            'malware_blocking_enabled' => 'boolean',
            'anonymous_access_enabled' => 'boolean',
        ];
    }

    public static function anonymousAccessAvailable(): bool
    {
        return (bool) config('pricore.composer.anonymous_access_enabled', true);
    }

    public function allowsAnonymousAccess(): bool
    {
        return $this->anonymous_access_enabled && static::anonymousAccessAvailable();
    }

    public function isTrialing(): bool
    {
        return $this->trial_ends_at !== null && $this->trial_ends_at->isFuture();
    }

    public function isTrialExpired(): bool
    {
        return $this->trial_ends_at !== null && $this->trial_ends_at->isPast();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_uuid', 'uuid');
    }

    /**
     * @return BelongsToMany<User, $this, OrganizationUserPivot, 'pivot'>
     */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'organization_users', 'organization_uuid', 'user_uuid', 'uuid', 'uuid')
            ->using(OrganizationUserPivot::class)
            ->withPivot('role', 'uuid')
            ->withTimestamps();
    }

    /**
     * The repositories that provide packages. Those of projects are reached
     * through the project.
     *
     * @return HasMany<Repository, $this>
     */
    public function repositories(): HasMany
    {
        return $this->hasMany(Repository::class, 'organization_uuid', 'uuid')->where('provides_packages', true);
    }

    /**
     * @return HasMany<Project, $this>
     */
    public function projects(): HasMany
    {
        return $this->hasMany(Project::class, 'organization_uuid', 'uuid');
    }

    /**
     * @return HasMany<Package, $this>
     */
    public function packages(): HasMany
    {
        return $this->hasMany(Package::class, 'organization_uuid', 'uuid');
    }

    /**
     * @return HasMany<AccessToken, $this>
     */
    public function accessTokens(): HasMany
    {
        return $this->hasMany(AccessToken::class, 'organization_uuid', 'uuid');
    }

    /**
     * @return HasMany<OrganizationInvitation, $this>
     */
    public function invitations(): HasMany
    {
        return $this->hasMany(OrganizationInvitation::class, 'organization_uuid', 'uuid');
    }

    /**
     * @return HasMany<OrganizationInvitation, $this>
     */
    public function pendingInvitations(): HasMany
    {
        return $this->invitations()->pending();
    }

    /**
     * @return HasMany<PackageDownload, $this>
     */
    public function downloads(): HasMany
    {
        return $this->hasMany(PackageDownload::class, 'organization_uuid', 'uuid');
    }

    /**
     * @return HasMany<ActivityLog, $this>
     */
    public function activityLogs(): HasMany
    {
        return $this->hasMany(ActivityLog::class, 'organization_uuid', 'uuid');
    }

    /**
     * @return HasMany<OrganizationSshKey, $this>
     */
    public function sshKeys(): HasMany
    {
        return $this->hasMany(OrganizationSshKey::class, 'organization_uuid', 'uuid');
    }

    /**
     * @return HasMany<Mirror, $this>
     */
    public function mirrors(): HasMany
    {
        return $this->hasMany(Mirror::class, 'organization_uuid', 'uuid');
    }
}
