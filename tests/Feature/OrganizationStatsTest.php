<?php

use App\Domains\Organization\Contracts\Enums\OrganizationRole;
use App\Domains\Repository\Contracts\Enums\RepositorySyncStatus;
use App\Models\AccessToken;
use App\Models\Organization;
use App\Models\Package;
use App\Models\Repository;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses()->group('organizations', 'stats');

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->organization = Organization::factory()->create();
    $this->organization->members()->attach($this->user->uuid, [
        'uuid' => Str::uuid()->toString(),
        'role' => OrganizationRole::Owner->value,
    ]);
});

describe('organization stats', function () {
    it('returns stats on organization show page', function () {
        $response = $this->actingAs($this->user)->get("/organizations/{$this->organization->slug}");

        $response->assertSuccessful();
        $response->assertInertia(fn ($page) => $page
            ->component('organizations/show')
            ->has('stats')
            ->has('stats.packagesCount')
            ->has('stats.repositoriesCount')
            ->has('stats.tokensCount')
            ->has('stats.membersCount')
        );
    });

    it('counts packages correctly', function () {
        Package::factory()->count(5)->create([
            'organization_uuid' => $this->organization->uuid,
        ]);

        $response = $this->actingAs($this->user)->get("/organizations/{$this->organization->slug}");

        $response->assertInertia(fn ($page) => $page
            ->where('stats.packagesCount', 5)
        );
    });

    it('counts repositories correctly', function () {
        Repository::factory()->count(3)->create([
            'organization_uuid' => $this->organization->uuid,
            'sync_status' => RepositorySyncStatus::Ok,
        ]);

        $response = $this->actingAs($this->user)->get("/organizations/{$this->organization->slug}");

        $response->assertInertia(fn ($page) => $page
            ->where('stats.repositoriesCount', 3)
        );
    });

    it('shows six priority tiles and counts all repository statuses within the organization', function () {
        Repository::factory()->for($this->organization)->count(8)->create([
            'sync_status' => RepositorySyncStatus::Ok,
            'last_synced_at' => now(),
        ]);
        Repository::factory()->for($this->organization)->create([
            'sync_status' => RepositorySyncStatus::Failed,
            'last_synced_at' => now()->subYear(),
        ]);
        Repository::factory()->for($this->organization)->create([
            'sync_status' => RepositorySyncStatus::Pending,
            'last_synced_at' => now()->subDay(),
        ]);
        Repository::factory()->for($this->organization)->create(['sync_status' => null, 'last_synced_at' => null]);
        Repository::factory()->create(['sync_status' => RepositorySyncStatus::Failed]);

        $this->actingAs($this->user)->get("/organizations/{$this->organization->slug}")
            ->assertInertia(fn ($page) => $page
                ->where('stats.repositoriesCount', 11)
                ->where('repositories.counts.success', 8)
                ->where('repositories.counts.danger', 1)
                ->where('repositories.counts.pending', 2)
                ->has('repositories.items', 6)
                ->where('repositories.items.0.syncStatus', 'failed')
                ->where('repositories.items.1.syncStatus', 'pending')
                ->where('repositories.items.2.syncStatus', null)
                ->where('repositories.items.3.syncStatus', 'ok')
            );
    });

    it('refreshes repository tiles and counts without rebuilding unrelated dashboard props', function () {
        $repository = Repository::factory()->for($this->organization)->create(['sync_status' => RepositorySyncStatus::Pending]);
        $response = $this->actingAs($this->user)->get("/organizations/{$this->organization->slug}");
        $repository->update(['sync_status' => RepositorySyncStatus::Failed]);

        DB::enableQueryLog();
        $response->assertInertia(fn ($page) => $page
            ->reloadOnly('repositories', fn ($partial) => $partial
                ->has('repositories.items', 1)
                ->where('repositories.items.0.syncStatus', 'failed')
                ->where('repositories.counts.pending', 0)
                ->where('repositories.counts.danger', 1)
                ->missing('stats')
                ->missing('onboarding')
                ->missing('gitCredentials')
            )
        );
        $queries = collect(DB::getQueryLog())->pluck('query')->implode("\n");
        DB::disableQueryLog();

        expect($queries)->not->toContain('package_downloads', 'access_tokens', 'user_git_credentials');
    });

    it('skips repository sync history on deferred dashboard requests', function () {
        Repository::factory()->for($this->organization)->create();
        $response = $this->actingAs($this->user)->get("/organizations/{$this->organization->slug}");

        DB::enableQueryLog();
        $response->assertInertia(fn ($page) => $page
            ->loadDeferredProps(fn ($partial) => $partial
                ->has('activityLogs')
                ->missing('repositories')
            )
        );
        $queries = collect(DB::getQueryLog())->pluck('query')->implode("\n");
        DB::disableQueryLog();

        expect($queries)->not->toContain('repository_sync_logs', 'status_group');
    });

    it('counts tokens correctly', function () {
        AccessToken::factory()->count(4)->forOrganization($this->organization)->neverExpires()->create();

        $response = $this->actingAs($this->user)->get("/organizations/{$this->organization->slug}");

        $response->assertInertia(fn ($page) => $page
            ->where('stats.tokensCount', 4)
        );
    });

    it('counts members correctly', function () {
        // We already have 1 owner from beforeEach
        User::factory()->count(3)->create()->each(function ($user) {
            $this->organization->members()->attach($user->uuid, [
                'uuid' => Str::uuid()->toString(),
                'role' => OrganizationRole::Member->value,
            ]);
        });

        $response = $this->actingAs($this->user)->get("/organizations/{$this->organization->slug}");

        $response->assertInertia(fn ($page) => $page
            ->where('stats.membersCount', 4) // 1 owner + 3 members
        );
    });

    it('handles empty organization gracefully', function () {
        $response = $this->actingAs($this->user)->get("/organizations/{$this->organization->slug}");

        $response->assertInertia(fn ($page) => $page
            ->where('stats.packagesCount', 0)
            ->where('stats.repositoriesCount', 0)
            ->where('repositories.counts.success', 0)
            ->where('repositories.counts.danger', 0)
            ->where('repositories.counts.pending', 0)
            ->where('stats.tokensCount', 0)
            ->where('stats.membersCount', 1) // The owner
        );
    });
});
