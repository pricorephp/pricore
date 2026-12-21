<?php

namespace App\Models;

use App\Domains\Security\Contracts\Enums\DismissalReason;
use App\Models\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A decision that an advisory needs no action for a package. It covers every
 * version of the package, but not advisories published later.
 *
 * @property string $uuid
 * @property string $package_uuid
 * @property string $security_advisory_uuid
 * @property string $dependency_name In lowercase, and empty when the package itself is vulnerable
 * @property DismissalReason $reason
 * @property string|null $note
 * @property string|null $dismissed_by_uuid
 * @property Carbon|null $expires_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Package $package
 * @property-read SecurityAdvisory $advisory
 * @property-read User|null $dismissedBy
 *
 * @method static Builder<static>|SecurityDismissal active()
 *
 * @mixin \Eloquent
 */
class SecurityDismissal extends Model
{
    use HasUuids;

    protected $guarded = ['uuid'];

    protected $casts = [
        'reason' => DismissalReason::class,
        'expires_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Package, $this>
     */
    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'package_uuid', 'uuid');
    }

    /**
     * @return BelongsTo<SecurityAdvisory, $this>
     */
    public function advisory(): BelongsTo
    {
        return $this->belongsTo(SecurityAdvisory::class, 'security_advisory_uuid', 'uuid');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function dismissedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dismissed_by_uuid', 'uuid');
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query
            ->whereNull('security_dismissals.expires_at')
            ->orWhere('security_dismissals.expires_at', '>', now()));
    }

    /**
     * The active dismissal of a match, to use as a subquery of a query on
     * security_advisory_matches.
     *
     * @return Builder<static>
     */
    public static function forOuterMatch(): Builder
    {
        return static::query()
            ->selectRaw('1')
            ->join('package_versions as dismissed_versions', 'dismissed_versions.package_uuid', '=', 'security_dismissals.package_uuid')
            ->whereColumn('dismissed_versions.uuid', 'security_advisory_matches.package_version_uuid')
            ->whereColumn('security_dismissals.security_advisory_uuid', 'security_advisory_matches.security_advisory_uuid')
            ->whereRaw("security_dismissals.dependency_name = LOWER(COALESCE(security_advisory_matches.dependency_name, ''))")
            ->active();
    }
}
