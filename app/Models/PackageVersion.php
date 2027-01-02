<?php

namespace App\Models;

use App\Domains\Repository\Contracts\Data\DistArchiveData;
use App\Domains\Repository\Services\GitProviders\GenericGitProvider;
use App\Models\Concerns\HasUuids;
use Database\Factories\PackageVersionFactory;
use Eloquent;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * @property string $uuid
 * @property string $package_uuid
 * @property string|null $pending_scan_uuid
 * @property string $version
 * @property string $normalized_version
 * @property array<array-key, mixed> $composer_json
 * @property string|null $readme
 * @property string|null $source_url
 * @property string|null $source_reference
 * @property string|null $source_tag
 * @property string|null $source_path
 * @property string|null $dist_url
 * @property string|null $dist_shasum
 * @property string|null $dist_path
 * @property int|null $dist_size
 * @property Carbon|null $dist_failed_at
 * @property Carbon|null $released_at
 * @property Carbon|null $published_at When this revision became available, which package authors can't influence
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Package $package
 * @property-read Collection<int, SecurityAdvisoryMatch> $advisoryMatches
 * @property-read Collection<int, DistArchive> $archives
 * @property-read DistArchive|null $currentArchive
 *
 * @method static Builder<static>|PackageVersion dev()
 * @method static \Database\Factories\PackageVersionFactory factory($count = null, $state = [])
 * @method static Builder<static>|PackageVersion newModelQuery()
 * @method static Builder<static>|PackageVersion newQuery()
 * @method static Builder<static>|PackageVersion orderBySemanticVersion(string $direction = 'desc')
 * @method static Builder<static>|PackageVersion query()
 * @method static Builder<static>|PackageVersion stable()
 * @method static Builder<static>|PackageVersion whereComposerJson($value)
 * @method static Builder<static>|PackageVersion whereCreatedAt($value)
 * @method static Builder<static>|PackageVersion whereDistUrl($value)
 * @method static Builder<static>|PackageVersion whereNormalizedVersion($value)
 * @method static Builder<static>|PackageVersion wherePackageUuid($value)
 * @method static Builder<static>|PackageVersion whereReadme($value)
 * @method static Builder<static>|PackageVersion whereReleasedAt($value)
 * @method static Builder<static>|PackageVersion whereSourceReference($value)
 * @method static Builder<static>|PackageVersion whereSourceUrl($value)
 * @method static Builder<static>|PackageVersion whereUpdatedAt($value)
 * @method static Builder<static>|PackageVersion whereUuid($value)
 * @method static Builder<static>|PackageVersion whereVersion($value)
 *
 * @mixin Eloquent
 */
class PackageVersion extends Model
{
    /** @use HasFactory<PackageVersionFactory> */
    use HasFactory;

    use HasUuids;

    protected $guarded = ['uuid', 'pending_scan_uuid'];

    protected $hidden = ['pending_scan_uuid'];

    protected $casts = [
        'composer_json' => 'array',
        'released_at' => 'datetime',
        'published_at' => 'datetime',
        'dist_failed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // A new token lets a scan acknowledge only the revision it actually read.
        static::saving(function (PackageVersion $version) {
            if (! $version->exists || $version->isDirty(['normalized_version', 'composer_json', 'source_reference', 'package_uuid'])) {
                $version->pending_scan_uuid = (string) Str::uuid();
            }

            // A tag moved to another commit counts as published again.
            if (! $version->isDirty('published_at') && (! $version->exists || $version->isDirty('source_reference'))) {
                $version->published_at = now();
            }
        });

        static::deleting(function (PackageVersion $version) {
            // A version owns every archive ever built for it, not just the one
            // dist_path points at. The rows themselves go by foreign key cascade.
            $paths = $version->archives->pluck('path')->push($version->dist_path)->filter()->unique()->all();

            DB::afterCommit(fn () => Storage::disk(config('pricore.dist.disk'))->delete($paths));
        });

        // Removing a version leaves the remaining versions' timestamps as they
        // were, so bump the package to move the metadata's Last-Modified.
        static::deleted(function (PackageVersion $version) {
            Package::query()->whereKey($version->package_uuid)->touch();
        });
    }

    /**
     * Everyone who can install the package gets this URL. Syncs use the
     * repository's own address, so the credentials in it are never needed here.
     *
     * @return Attribute<string|null, string|null>
     */
    protected function sourceUrl(): Attribute
    {
        $strip = fn (?string $url): ?string => $url === null ? null : GenericGitProvider::stripUrlCredentials($url);

        return Attribute::make(get: $strip, set: $strip);
    }

    /**
     * @return BelongsTo<Package, $this>
     */
    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'package_uuid', 'uuid');
    }

    /**
     * @return HasMany<SecurityAdvisoryMatch, $this>
     */
    public function advisoryMatches(): HasMany
    {
        return $this->hasMany(SecurityAdvisoryMatch::class, 'package_version_uuid', 'uuid');
    }

    /**
     * @return HasMany<DistArchive, $this>
     */
    public function archives(): HasMany
    {
        return $this->hasMany(DistArchive::class, 'package_version_uuid', 'uuid');
    }

    /**
     * @return HasOne<DistArchive, $this>
     */
    public function currentArchive(): HasOne
    {
        return $this->hasOne(DistArchive::class, 'package_version_uuid', 'uuid')
            ->whereNull('detached_at');
    }

    /**
     * The archive URL advertised to Composer. Built from the current app URL,
     * because dist_url keeps the host the version was synced under and would
     * go stale after APP_URL changes; the column only marks that an archive exists.
     */
    public function distDownloadUrl(): ?string
    {
        $organization = $this->package->organization;

        if (! $this->source_reference || ! $organization) {
            return null;
        }

        if (! $this->dist_url && ! $this->fetchesDistOnDemand()) {
            return null;
        }

        return DistArchiveData::urlFor(
            organizationSlug: $organization->slug,
            packageName: $this->package->name,
            version: $this->version,
            reference: $this->source_reference,
        );
    }

    /**
     * Whether the archive is not stored yet but will be fetched from the
     * upstream registry when Composer first downloads it.
     */
    public function fetchesDistOnDemand(): bool
    {
        return isset($this->composer_json['dist']['url'])
            && $this->source_reference !== null
            && $this->package->mirror?->downloadsDistsOnDemand() === true;
    }

    /**
     * @param  Builder<PackageVersion>  $query
     * @return Builder<PackageVersion>
     */
    public function scopeStable(Builder $query): Builder
    {
        // Only include semantic versions (e.g., 1.0.0, v0.7.16)
        // Normalized versions always start with a digit, even for v-prefixed versions
        return $query->whereRaw("SUBSTR(normalized_version, 1, 1) BETWEEN '0' AND '9'")
            ->whereNotLike('normalized_version', '%-dev');
    }

    /**
     * Lock files created before versions kept their v prefix reference dist
     * URLs without it, so match the version with and without the prefix.
     *
     * @param  Builder<PackageVersion>  $query
     * @return Builder<PackageVersion>
     */
    public function scopeMatchingVersion(Builder $query, string $version): Builder
    {
        $candidates = match (true) {
            preg_match('/^\d/', $version) === 1 => [$version, "v{$version}"],
            preg_match('/^v\d/', $version) === 1 => [$version, substr($version, 1)],
            default => [$version],
        };

        return $query->whereIn('version', $candidates);
    }

    /**
     * @param  Builder<PackageVersion>  $query
     * @return Builder<PackageVersion>
     */
    public function scopeDev(Builder $query): Builder
    {
        return $query->where(function (Builder $query) {
            $query->whereLike('version', 'dev-%')
                ->orWhereLike('version', '%-dev')
                ->orWhereLike('normalized_version', 'dev-%')
                ->orWhereLike('normalized_version', '%-dev');
        });
    }

    /**
     * Order by semantic version (highest first).
     * Parses normalized_version (format: MAJOR.MINOR.PATCH.BUILD) and sorts numerically.
     *
     * @param  Builder<PackageVersion>  $query
     * @return Builder<PackageVersion>
     */
    public function scopeOrderBySemanticVersion(Builder $query, string $direction = 'desc'): Builder
    {
        /** @var Connection $connection */
        $connection = $query->getConnection();

        return $query->orderByRaw(static::semanticVersionOrderSql($connection->getDriverName(), $direction)); // @phpstan-ignore argument.type
    }

    /**
     * The ORDER BY clause behind orderBySemanticVersion(), also usable in a
     * window function to rank versions within each package.
     */
    public static function semanticVersionOrderSql(string $driver, string $direction = 'desc'): string
    {
        $direction = strtolower($direction) === 'asc' ? 'asc' : 'desc';

        if ($driver === 'sqlite') {
            $isSemver = "normalized_version GLOB '[0-9]*.[0-9]*'";

            $substr1 = "SUBSTR(normalized_version, 1, INSTR(normalized_version || '.', '.') - 1)";
            $substr2 = "SUBSTR(normalized_version, INSTR(normalized_version, '.') + 1, INSTR(SUBSTR(normalized_version, INSTR(normalized_version, '.') + 1) || '.', '.') - 1)";
            $substr3 = "SUBSTR(normalized_version, INSTR(SUBSTR(normalized_version, INSTR(normalized_version, '.') + 1), '.') + INSTR(normalized_version, '.') + 1, INSTR(SUBSTR(normalized_version, INSTR(SUBSTR(normalized_version, INSTR(normalized_version, '.') + 1), '.') + INSTR(normalized_version, '.') + 1) || '.', '.') - 1)";

            $part = fn (string $substr): string => "CASE WHEN {$isSemver} THEN CAST({$substr} AS INTEGER) ELSE NULL END";

            return "({$isSemver}) DESC, ".
                "{$part($substr1)} {$direction}, ".
                "{$part($substr2)} {$direction}, ".
                "{$part($substr3)} {$direction}, ".
                "released_at {$direction}, ".
                "version {$direction}";
        }

        if (in_array($driver, ['mysql', 'mariadb'])) {
            $isSemver = "normalized_version REGEXP '^[0-9]+(\\.[0-9]+){0,3}$'";
            $part = fn (int $index): string => "CASE WHEN {$isSemver} THEN CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(normalized_version, '.', {$index}), '.', -1) AS UNSIGNED) ELSE NULL END";

            return "({$isSemver}) DESC, ".
                "{$part(1)} {$direction}, ".
                "{$part(2)} {$direction}, ".
                "{$part(3)} {$direction}, ".
                "released_at {$direction}, ".
                "version {$direction}";
        }

        if ($driver === 'pgsql') {
            $isSemver = "normalized_version ~ '^[0-9]+(\\.[0-9]+){0,3}$'";
            $part = fn (int $index): string => "CASE WHEN {$isSemver} THEN COALESCE(NULLIF(SPLIT_PART(normalized_version, '.', {$index}), ''), '0')::int ELSE NULL END";

            return "({$isSemver}) DESC, ".
                "{$part(1)} {$direction} NULLS LAST, ".
                "{$part(2)} {$direction} NULLS LAST, ".
                "{$part(3)} {$direction} NULLS LAST, ".
                "released_at {$direction} NULLS LAST, ".
                "version {$direction}";
        }

        return "normalized_version {$direction}";
    }
}
