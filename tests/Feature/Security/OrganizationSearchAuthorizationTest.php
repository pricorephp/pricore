<?php

use App\Domains\Organization\Contracts\Enums\OrganizationRole;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Organization;
use App\Models\Package;
use App\Models\Repository;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

uses()->group('security', 'authorization');

beforeEach(function () {
    $this->withoutVite();
    config(['inertia.ssr.enabled' => false]);
    Http::preventStrayRequests();
    $this->inertiaHeaders = [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(Request::create('/')) ?? '',
    ];

    $this->organization = Organization::factory()->create();
    $this->repository = Repository::factory()->forOrganization($this->organization)->create([
        'name' => 'Private repository search fixture',
    ]);
    $this->package = Package::factory()
        ->forOrganization($this->organization)
        ->forRepository($this->repository)
        ->create(['name' => 'private/search-fixture', 'description' => 'Private package description']);

    $this->user = User::factory()->create();
    // Membership elsewhere must not grant access to the requested organization.
    $otherOrganization = Organization::factory()->create();
    $otherOrganization->members()->attach($this->user->uuid, [
        'uuid' => Str::uuid()->toString(),
        'role' => OrganizationRole::Member->value,
    ]);
});

it('denies search to non-members and removed members', function (bool $removedMember) {
    if ($removedMember) {
        $this->organization->members()->attach($this->user->uuid, [
            'uuid' => Str::uuid()->toString(),
            'role' => OrganizationRole::Member->value,
        ]);
        $this->organization->members()->detach($this->user->uuid);
    }

    $this->actingAs($this->user)
        ->getJson(route('organizations.search', [$this->organization, 'query' => 'search']))
        ->assertForbidden()
        ->assertDontSee($this->package->uuid)
        ->assertDontSee($this->repository->uuid);
})->with([false, true]);

it('no longer shares package and repository lists with every page', function (bool $inertia) {
    $this->organization->members()->attach($this->user->uuid, [
        'uuid' => Str::uuid()->toString(),
        'role' => OrganizationRole::Member->value,
    ]);

    $response = $this->actingAs($this->user)
        ->get(route('organizations.show', $this->organization), $inertia ? $this->inertiaHeaders : []);
    $response->assertOk();
    $page = $inertia ? $response->json() : json_decode(json_encode($response->viewData('page')), true);

    expect($page['props'])->not->toHaveKey('search');
})->with([false, true]);

it('returns matching packages and repositories to members', function () {
    $this->organization->members()->attach($this->user->uuid, [
        'uuid' => Str::uuid()->toString(),
        'role' => OrganizationRole::Member->value,
    ]);

    $this->actingAs($this->user)
        ->getJson(route('organizations.search', [$this->organization, 'query' => 'search']))
        ->assertOk()
        ->assertJsonCount(1, 'packages')
        ->assertJsonPath('packages.0.uuid', $this->package->uuid)
        ->assertJsonPath('packages.0.name', $this->package->name)
        ->assertJsonCount(1, 'repositories')
        ->assertJsonPath('repositories.0.uuid', $this->repository->uuid)
        ->assertJsonPath('repositories.0.organizationSlug', $this->organization->slug);
});
