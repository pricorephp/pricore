<?php

namespace Database\Factories;

use App\Models\Project;
use App\Models\ProjectPackage;
use Composer\Semver\VersionParser;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;

/**
 * @extends Factory<ProjectPackage>
 */
class ProjectPackageFactory extends Factory
{
    /**
     * @var class-string<Model>
     */
    protected $model = ProjectPackage::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_uuid' => Project::factory(),
            'name' => fake()->unique()->slug(1).'/'.fake()->slug(1),
            'version' => '1.0.0',
            'normalized_version' => fn (array $attributes) => (new VersionParser)->normalize($attributes['version']),
            'is_dev' => false,
            'root_constraint' => null,
            'dependency_path' => [],
            'requirements' => [],
        ];
    }
}
