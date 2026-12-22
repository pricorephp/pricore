<?php

namespace App\Models;

use App\Domains\Project\Contracts\Enums\PackageResolution;
use App\Models\Concerns\HasUuids;
use Database\Factories\ProjectPackageFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A package in a project's composer.lock.
 *
 * @property string $uuid
 * @property string $project_uuid
 * @property string $name In lowercase
 * @property string $version
 * @property string $normalized_version
 * @property bool $is_dev
 * @property string|null $root_constraint What composer.json requires, null for an indirect dependency
 * @property bool $is_root_dev Whether composer.json has it in require-dev; also possible when is_dev is false, as another package can need it in production
 * @property array<int, string> $dependency_path From the package the project requires to the one that requires this one
 * @property array<int, array{name: string, constraint: string, as?: string}> $requirements
 * @property string|null $abandoned The suggested replacement, or empty when there is none
 * @property PackageResolution|null $resolution Null when nothing needs to be resolved
 * @property string|null $fixed_in
 * @property array<int, array{name: string, constraint: string, as?: string}>|null $blockers
 * @property bool $is_malware
 * @property-read Project $project
 * @property-read Collection<int, SecurityAdvisory> $advisories
 *
 * @method static ProjectPackageFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class ProjectPackage extends Model
{
    /** @use HasFactory<ProjectPackageFactory> */
    use HasFactory, HasUuids;

    public $timestamps = false;

    protected $guarded = ['uuid'];

    protected $casts = [
        'is_dev' => 'boolean',
        'is_root_dev' => 'boolean',
        'dependency_path' => 'array',
        'requirements' => 'array',
        'resolution' => PackageResolution::class,
        'blockers' => 'array',
        'is_malware' => 'boolean',
    ];

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_uuid', 'uuid');
    }

    /**
     * @return BelongsToMany<SecurityAdvisory, $this>
     */
    public function advisories(): BelongsToMany
    {
        return $this->belongsToMany(SecurityAdvisory::class, 'project_package_advisories', 'project_package_uuid', 'security_advisory_uuid', 'uuid', 'uuid');
    }
}
