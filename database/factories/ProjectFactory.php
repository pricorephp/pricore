<?php

namespace Database\Factories;

use App\Domains\Project\Contracts\Enums\ProjectSyncStatus;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Repository;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;

/**
 * @extends Factory<Project>
 */
class ProjectFactory extends Factory
{
    /**
     * @var class-string<Model>
     */
    protected $model = Project::class;

    /**
     * A project whose lock file has been read.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_uuid' => Organization::factory(),
            'repository_uuid' => fn (array $attributes) => Repository::factory()->github()->forProjects()->state(['organization_uuid' => $attributes['organization_uuid']]),
            'name' => fake()->unique()->slug(2),
            'path' => '',
            'synced_branch' => 'main',
            'sync_status' => ProjectSyncStatus::Ok,
            'content_hash' => fake()->sha256(),
            'lock_commit' => fake()->sha1(),
            'lock_changed_at' => now()->subWeek(),
            'last_synced_at' => now(),
        ];
    }

    /**
     * Indicate that the lock file has not been read yet.
     */
    public function pending(): static
    {
        return $this->state(fn (array $attributes) => [
            'synced_branch' => null,
            'sync_status' => ProjectSyncStatus::Pending,
            'content_hash' => null,
            'lock_commit' => null,
            'lock_changed_at' => null,
            'last_synced_at' => null,
        ]);
    }
}
