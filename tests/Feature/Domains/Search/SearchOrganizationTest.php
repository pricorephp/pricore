<?php

use App\Domains\Search\Actions\SearchOrganizationAction;
use App\Models\Mirror;
use App\Models\Organization;
use App\Models\Package;
use App\Models\User;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->organization = Organization::factory()->create(['owner_uuid' => $this->user->uuid]);
    $this->organization->members()->attach($this->user->uuid, [
        'role' => 'owner',
        'uuid' => (string) Str::uuid(),
    ]);
});

it('returns nothing for an empty query', function () {
    Package::factory()->forOrganization($this->organization)->create(['name' => 'acme/billing']);

    $this->actingAs($this->user)
        ->getJson(route('organizations.search', $this->organization))
        ->assertOk()
        ->assertExactJson(['packages' => [], 'repositories' => [], 'projects' => []]);
});

it('matches package names and descriptions as literal text', function () {
    Package::factory()->forOrganization($this->organization)->create(['name' => 'acme/snake_case']);
    Package::factory()->forOrganization($this->organization)->create(['name' => 'acme/snakexcase']);
    Package::factory()->forOrganization($this->organization)->create([
        'name' => 'acme/tools',
        'description' => 'Helpers for snake_case strings',
    ]);

    $this->actingAs($this->user)
        ->getJson(route('organizations.search', [$this->organization, 'query' => 'snake_case']))
        ->assertOk()
        ->assertJsonCount(2, 'packages')
        ->assertJsonPath('packages.0.name', 'acme/snake_case')
        ->assertJsonPath('packages.1.name', 'acme/tools');
});

it('lists own packages before mirrored packages and caps the results', function () {
    $mirror = Mirror::factory()->create(['organization_uuid' => $this->organization->uuid]);

    Package::factory()->forOrganization($this->organization)->count(12)->sequence(
        fn ($sequence) => ['name' => 'aaa/mirrored-'.$sequence->index, 'mirror_uuid' => $mirror->uuid],
    )->create();
    Package::factory()->forOrganization($this->organization)->create(['name' => 'zzz/mirrored-own']);

    $response = $this->actingAs($this->user)
        ->getJson(route('organizations.search', [$this->organization, 'query' => 'mirrored']))
        ->assertOk()
        ->assertJsonCount(SearchOrganizationAction::LIMIT, 'packages');

    expect($response->json('packages.0.name'))->toBe('zzz/mirrored-own');
});

it('does not return packages of other organizations', function () {
    Package::factory()->forOrganization(Organization::factory()->create())->create(['name' => 'other/billing']);

    $this->actingAs($this->user)
        ->getJson(route('organizations.search', [$this->organization, 'query' => 'billing']))
        ->assertOk()
        ->assertJsonCount(0, 'packages');
});
