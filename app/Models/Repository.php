<?php

namespace App\Models;

use App\Domains\Repository\Contracts\Enums\GitProvider;
use App\Domains\Repository\Contracts\Enums\RepositorySyncStatus;
use App\Domains\Repository\Services\GitProviders\GenericGitProvider;
use App\Models\Concerns\HasUuids;
use Database\Factories\RepositoryFactory;
use Eloquent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $uuid
 * @property string $organization_uuid
 * @property string|null $credential_user_uuid
 * @property string|null $git_credential_uuid
 * @property string|null $ssh_key_uuid
 * @property string $name
 * @property GitProvider $provider
 * @property string $repo_identifier
 * @property string|null $custom_base_url
 * @property string|null $default_branch
 * @property bool $provides_packages False for a connection that only reads the lock files of projects
 * @property array<int, string>|null $package_paths
 * @property string|null $tag_format
 * @property Carbon|null $full_sync_requested_at
 * @property Carbon|null $sync_requested_at
 * @property string|null $webhook_id
 * @property string|null $webhook_secret
 * @property Carbon|null $last_synced_at
 * @property RepositorySyncStatus|null $sync_status
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $credentialUser
 * @property-read UserGitCredential|null $gitCredential
 * @property-read Organization $organization
 * @property-read OrganizationSshKey|null $sshKey
 * @property-read Collection<int, Package> $packages
 * @property-read int|null $packages_count
 * @property-read Collection<int, Project> $projects
 * @property-read Collection<int, RepositorySyncLog> $syncLogs
 * @property-read int|null $sync_logs_count
 * @property-read Collection<int, RepositoryEmptyRef> $emptyRefs
 *
 * @method static RepositoryFactory factory($count = null, $state = [])
 * @method static Builder<static>|Repository newModelQuery()
 * @method static Builder<static>|Repository newQuery()
 * @method static Builder<static>|Repository query()
 * @method static Builder<static>|Repository whereCreatedAt($value)
 * @method static Builder<static>|Repository whereDefaultBranch($value)
 * @method static Builder<static>|Repository whereLastSyncedAt($value)
 * @method static Builder<static>|Repository whereName($value)
 * @method static Builder<static>|Repository whereOrganizationUuid($value)
 * @method static Builder<static>|Repository whereProvider($value)
 * @method static Builder<static>|Repository whereRepoIdentifier($value)
 * @method static Builder<static>|Repository whereSyncStatus($value)
 * @method static Builder<static>|Repository whereUpdatedAt($value)
 * @method static Builder<static>|Repository whereUuid($value)
 *
 * @mixin Eloquent
 */
class Repository extends Model
{
    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'provides_packages' => true,
    ];

    /** @use HasFactory<RepositoryFactory> */
    use HasFactory, HasUuids;

    protected $guarded = ['uuid'];

    protected $casts = [
        'provider' => GitProvider::class,
        'sync_status' => RepositorySyncStatus::class,
        'last_synced_at' => 'datetime',
        'webhook_secret' => 'encrypted',
        'provides_packages' => 'boolean',
        'package_paths' => 'array',
        'full_sync_requested_at' => 'datetime',
        'sync_requested_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_uuid', 'uuid');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function credentialUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'credential_user_uuid', 'uuid');
    }

    /**
     * @return BelongsTo<UserGitCredential, $this>
     */
    public function gitCredential(): BelongsTo
    {
        return $this->belongsTo(UserGitCredential::class, 'git_credential_uuid', 'uuid');
    }

    /**
     * @return BelongsTo<OrganizationSshKey, $this>
     */
    public function sshKey(): BelongsTo
    {
        return $this->belongsTo(OrganizationSshKey::class, 'ssh_key_uuid', 'uuid');
    }

    /**
     * @return HasMany<Package, $this>
     */
    public function packages(): HasMany
    {
        return $this->hasMany(Package::class, 'repository_uuid', 'uuid');
    }

    /**
     * @return HasMany<Project, $this>
     */
    public function projects(): HasMany
    {
        return $this->hasMany(Project::class, 'repository_uuid', 'uuid');
    }

    /**
     * @return HasMany<RepositorySyncLog, $this>
     */
    public function syncLogs(): HasMany
    {
        return $this->hasMany(RepositorySyncLog::class, 'repository_uuid', 'uuid');
    }

    /**
     * @return HasMany<RepositoryEmptyRef, $this>
     */
    public function emptyRefs(): HasMany
    {
        return $this->hasMany(RepositoryEmptyRef::class, 'repository_uuid', 'uuid');
    }

    /**
     * The identifier to show or return to anyone. A generic Git URL may hold
     * credentials in repo_identifier, which only git itself should get.
     */
    public function publicIdentifier(): string
    {
        return GenericGitProvider::stripUrlCredentials($this->repo_identifier);
    }

    /**
     * Whether the repository or its organization was deleted since this model was
     * loaded. Organizations are soft deleted, which keeps their repositories.
     *
     * @phpstan-impure
     */
    public function wasDeleted(): bool
    {
        return static::query()->whereKey($this->uuid)->whereHas('organization')->doesntExist();
    }
}
