<?php

namespace App\Models;

use App\Domains\Security\Contracts\Enums\AdvisoryExposure;
use App\Domains\Security\Contracts\Enums\AdvisoryMatchType;
use App\Models\Concerns\HasUuids;
use Database\Factories\SecurityAdvisoryMatchFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $uuid
 * @property string $security_advisory_uuid
 * @property string $package_version_uuid
 * @property AdvisoryMatchType $match_type
 * @property string|null $dependency_name
 * @property AdvisoryExposure $exposure
 * @property string|null $fixed_in The first fixed versions, separated by commas
 * @property Carbon|null $notified_at
 * @property bool|null $is_dismissed Only loaded by withDismissed()
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read SecurityAdvisory $advisory
 * @property-read PackageVersion $packageVersion
 *
 * @method static Builder<static>|SecurityAdvisoryMatch actionable()
 * @method static Builder<static>|SecurityAdvisoryMatch withDismissed()
 * @method static SecurityAdvisoryMatchFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class SecurityAdvisoryMatch extends Model
{
    /** @use HasFactory<SecurityAdvisoryMatchFactory> */
    use HasFactory, HasUuids;

    protected $guarded = ['uuid'];

    protected $attributes = [
        'exposure' => AdvisoryExposure::Affected->value,
    ];

    protected $casts = [
        'match_type' => AdvisoryMatchType::class,
        'exposure' => AdvisoryExposure::class,
        'notified_at' => 'datetime',
        'is_dismissed' => 'boolean',
    ];

    public function needsAction(): bool
    {
        return $this->exposure->isAffected() && ! $this->is_dismissed;
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeWithDismissed(Builder $query): void
    {
        $query->addSelect(['is_dismissed' => SecurityDismissal::forOuterMatch()->limit(1)]);
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeActionable(Builder $query): void
    {
        $query->where('security_advisory_matches.exposure', AdvisoryExposure::Affected)
            ->whereNotExists(SecurityDismissal::forOuterMatch());
    }

    /**
     * @return BelongsTo<SecurityAdvisory, $this>
     */
    public function advisory(): BelongsTo
    {
        return $this->belongsTo(SecurityAdvisory::class, 'security_advisory_uuid', 'uuid');
    }

    /**
     * @return BelongsTo<PackageVersion, $this>
     */
    public function packageVersion(): BelongsTo
    {
        return $this->belongsTo(PackageVersion::class, 'package_version_uuid', 'uuid');
    }
}
