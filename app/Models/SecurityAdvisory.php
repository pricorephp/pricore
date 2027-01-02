<?php

namespace App\Models;

use App\Domains\Security\Contracts\Enums\AdvisorySeverity;
use App\Models\Concerns\HasUuids;
use Database\Factories\SecurityAdvisoryFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * @property string $uuid
 * @property string $advisory_id
 * @property string $package_name
 * @property string $title
 * @property string|null $link
 * @property string|null $cve
 * @property string $affected_versions
 * @property AdvisorySeverity $severity
 * @property array<int, array{name: string, remoteId: string}>|null $sources
 * @property Carbon|null $reported_at
 * @property string|null $composer_repository
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, SecurityAdvisoryMatch> $matches
 *
 * @method static SecurityAdvisoryFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class SecurityAdvisory extends Model
{
    /** @use HasFactory<SecurityAdvisoryFactory> */
    use HasFactory, HasUuids;

    protected $guarded = ['uuid'];

    protected $casts = [
        'sources' => 'array',
        'reported_at' => 'datetime',
        'severity' => AdvisorySeverity::class,
    ];

    /**
     * @return HasMany<SecurityAdvisoryMatch, $this>
     */
    public function matches(): HasMany
    {
        return $this->hasMany(SecurityAdvisoryMatch::class, 'security_advisory_uuid', 'uuid');
    }

    /**
     * Upstream spellings differ in case, so look names up in lowercase.
     *
     * @param  array<int, string>  $names  In lowercase
     * @return array<string, array<int, self>>
     */
    public static function byPackageName(array $names): array
    {
        // Use the ordinary index for case-insensitive MySQL collations and
        // the expression index on SQLite and PostgreSQL.
        $connection = (new self)->getConnection();
        $column = in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)
            && str_ends_with((string) $connection->getConfig('collation'), '_ci')
            ? 'package_name'
            : DB::raw('LOWER(package_name)');

        $advisories = [];
        foreach (array_chunk($names, 500) as $chunk) {
            foreach (self::whereIn($column, $chunk)->get(['uuid', 'package_name', 'affected_versions']) as $advisory) {
                $advisories[strtolower($advisory->package_name)][] = $advisory;
            }
        }

        return $advisories;
    }
}
