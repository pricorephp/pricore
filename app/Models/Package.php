<?php

namespace App\Models;

use App\Models\Concerns\HasUuids;
use Database\Factories\PackageFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Carbon;

/**
 * @property string $uuid
 * @property string $organization_uuid
 * @property string|null $repository_uuid
 * @property string|null $mirror_uuid
 * @property string $name
 * @property string|null $description
 * @property string|null $type
 * @property string $visibility
 * @property bool $is_proxy
 * @property bool $is_artifact
 * @property int $dist_keep_last_releases
 * @property string|null $source_path
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Organization|null $organization
 * @property-read Repository|null $repository
 * @property-read Mirror|null $mirror
 * @property-read Collection<int, PackageVersion> $versions
 * @property-read Collection<int, DistArchive> $distArchives
 * @property-read int|null $versions_count
 * @property-read Collection<int, PackageDownload> $downloads
 * @property-read int|null $downloads_count
 * @property-read Collection<int, PackageView> $views
 * @property-read int|null $views_count
 * @property-read Collection<int, SecurityAdvisoryMatch> $advisoryMatches
 *
 * @method static \Database\Factories\PackageFactory factory($count = null, $state = [])
 * @method static Builder<static>|Package newModelQuery()
 * @method static Builder<static>|Package newQuery()
 * @method static Builder<static>|Package query()
 * @method static Builder<static>|Package whereCreatedAt($value)
 * @method static Builder<static>|Package whereDescription($value)
 * @method static Builder<static>|Package whereIsProxy($value)
 * @method static Builder<static>|Package whereName($value)
 * @method static Builder<static>|Package whereOrganizationUuid($value)
 * @method static Builder<static>|Package whereRepositoryUuid($value)
 * @method static Builder<static>|Package whereType($value)
 * @method static Builder<static>|Package whereUpdatedAt($value)
 * @method static Builder<static>|Package whereUuid($value)
 * @method static Builder<static>|Package whereVisibility($value)
 *
 * @mixin \Eloquent
 */
class Package extends Model
{
    /** @use HasFactory<PackageFactory> */
    use HasFactory, HasUuids;

    protected $guarded = ['uuid'];

    protected $casts = [
        'is_proxy' => 'boolean',
        'is_artifact' => 'boolean',
    ];

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_uuid', 'uuid');
    }

    /**
     * Archives of a package synced from a repository can be built again from it,
     * so retention may drop their files and keep the rows to rebuild them from.
     */
    public function hasRebuildableDists(): bool
    {
        return $this->repository_uuid !== null && ! $this->is_artifact;
    }

    /**
     * @return BelongsTo<Repository, $this>
     */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class, 'repository_uuid', 'uuid');
    }

    /**
     * @return BelongsTo<Mirror, $this>
     */
    public function mirror(): BelongsTo
    {
        return $this->belongsTo(Mirror::class, 'mirror_uuid', 'uuid');
    }

    /**
     * @return HasMany<PackageVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(PackageVersion::class, 'package_uuid', 'uuid');
    }

    /**
     * @param  Builder<Package>  $query
     * @return Builder<Package>
     */
    public function scopeWithLatestStableVersion(Builder $query): Builder
    {
        return $query->addSelect([
            'latest_stable_version' => PackageVersion::query()
                ->select('version')
                ->whereColumn('package_uuid', 'packages.uuid')
                ->stable()
                ->orderBySemanticVersion()
                ->limit(1),
        ]);
    }

    public function latestStableVersionName(): ?string
    {
        // A projected null means the package has no stable release.
        if (array_key_exists('latest_stable_version', $this->getAttributes())) {
            return $this->getAttribute('latest_stable_version');
        }

        return $this->versions()->stable()->orderBySemanticVersion()->value('version');
    }

    /**
     * Every archive built for this package, across all its versions. Denormalized
     * onto the package so files can be purged in bulk before a cascade delete.
     *
     * @return HasMany<DistArchive, $this>
     */
    public function distArchives(): HasMany
    {
        return $this->hasMany(DistArchive::class, 'package_uuid', 'uuid');
    }

    /**
     * @return HasMany<PackageDownload, $this>
     */
    public function downloads(): HasMany
    {
        return $this->hasMany(PackageDownload::class, 'package_uuid', 'uuid');
    }

    /**
     * @return HasMany<PackageView, $this>
     */
    public function views(): HasMany
    {
        return $this->hasMany(PackageView::class, 'package_uuid', 'uuid');
    }

    /**
     * @return HasManyThrough<SecurityAdvisoryMatch, PackageVersion, $this>
     */
    public function advisoryMatches(): HasManyThrough
    {
        return $this->hasManyThrough(
            related: SecurityAdvisoryMatch::class,
            through: PackageVersion::class,
            firstKey: 'package_uuid',
            secondKey: 'package_version_uuid',
            localKey: 'uuid',
            secondLocalKey: 'uuid',
        );
    }
}
