<?php

namespace App\Models;

use App\Domains\Project\Contracts\Enums\ProjectSyncStatus;
use App\Models\Concerns\HasUuids;
use Database\Factories\ProjectFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An application that uses packages, as opposed to a repository, which provides
 * them. Its packages are what composer.lock on one branch says is installed.
 *
 * @property string $uuid
 * @property string $organization_uuid
 * @property string $repository_uuid
 * @property string $name
 * @property string $path The directory of composer.lock, empty for the repository root
 * @property string|null $branch Null follows the default branch
 * @property string|null $synced_branch
 * @property ProjectSyncStatus $sync_status
 * @property string|null $sync_error
 * @property string|null $content_hash
 * @property string|null $lock_commit
 * @property Carbon|null $lock_changed_at
 * @property Carbon|null $last_synced_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Organization $organization
 * @property-read Repository $repository
 * @property-read Collection<int, ProjectPackage> $packages
 * @property-read int|null $packages_count
 *
 * @method static ProjectFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class Project extends Model
{
    /** @use HasFactory<ProjectFactory> */
    use HasFactory, HasUuids;

    protected $guarded = ['uuid'];

    protected $casts = [
        'sync_status' => ProjectSyncStatus::class,
        'lock_changed_at' => 'datetime',
        'last_synced_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_uuid', 'uuid');
    }

    /**
     * @return BelongsTo<Repository, $this>
     */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class, 'repository_uuid', 'uuid');
    }

    /**
     * @return HasMany<ProjectPackage, $this>
     */
    public function packages(): HasMany
    {
        return $this->hasMany(ProjectPackage::class, 'project_uuid', 'uuid');
    }

    public function filePath(string $file): string
    {
        return ltrim("{$this->path}/{$file}", '/');
    }

    public static function nameFor(Repository $repository, string $path): string
    {
        return $path === '' ? $repository->name : "{$repository->name}/{$path}";
    }
}
