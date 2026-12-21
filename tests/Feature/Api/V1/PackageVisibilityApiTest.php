<?php

use App\Domains\Organization\Contracts\Enums\OrganizationRole;
use App\Models\AccessToken;
use App\Models\Mirror;
use App\Models\Organization;
use App\Models\Package;
use App\Models\PackageVersion;
use App\Models\Repository;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Tests\Fakes\FakePackageAccessResolver;

beforeEach(function () {
    Queue::fake();

    $this->user = User::factory()->create();
    $this->organization = Organization::factory()->create(['slug' => 'acme', 'owner_uuid' => $this->user->uuid]);
    joinOrganization($this->organization, $this->user, OrganizationRole::Owner);

    $this->repository = Repository::factory()->forOrganization($this->organization)->create();
    $this->mirror = Mirror::factory()->create(['organization_uuid' => $this->organization->uuid]);

    $this->visible = Package::factory()->forOrganization($this->organization)->forRepository($this->repository)->create(['name' => 'acme/visible']);
    $this->hidden = Package::factory()->forOrganization($this->organization)->forRepository($this->repository)->create(['name' => 'acme/hidden']);
    Package::factory()->forOrganization($this->organization)->create(['name' => 'vendor/visible', 'mirror_uuid' => $this->mirror->uuid, 'repository_uuid' => null]);
    Package::factory()->forOrganization($this->organization)->create(['name' => 'vendor/hidden', 'mirror_uuid' => $this->mirror->uuid, 'repository_uuid' => null]);

    $this->hiddenVersion = PackageVersion::factory()->forPackage($this->hidden)->create();

    $this->fakePackageAccessResolver = FakePackageAccessResolver::hiding('acme/hidden', 'vendor/hidden');
    $this->token = personalAccessToken($this->user);
});

it('lists only visible packages, asking about the request token', function () {
    $this->withToken($this->token)
        ->getJson('/api/v1/organizations/acme/packages')
        ->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.*.name', ['acme/visible', 'vendor/visible']);

    expect($this->fakePackageAccessResolver->actors)->each(fn ($actor) => $actor->toBeInstanceOf(AccessToken::class));
});

it('answers a hidden package and its versions with not found', function () {
    $this->withToken($this->token)->getJson("/api/v1/organizations/acme/packages/{$this->visible->uuid}")->assertOk();
    $this->withToken($this->token)->getJson("/api/v1/organizations/acme/packages/{$this->visible->uuid}/versions")->assertOk();

    $this->withToken($this->token)->getJson("/api/v1/organizations/acme/packages/{$this->hidden->uuid}")->assertNotFound();
    $this->withToken($this->token)->getJson("/api/v1/organizations/acme/packages/{$this->hidden->uuid}/versions")->assertNotFound();
});

it('does not delete a hidden package or its versions', function () {
    $this->withToken($this->token)
        ->deleteJson("/api/v1/organizations/acme/packages/{$this->hidden->uuid}/versions/{$this->hiddenVersion->uuid}")
        ->assertNotFound();

    $this->withToken($this->token)
        ->deleteJson("/api/v1/organizations/acme/packages/{$this->hidden->uuid}")
        ->assertNotFound();

    expect($this->hidden->fresh())->not->toBeNull()
        ->and($this->hiddenVersion->fresh())->not->toBeNull();
});

it('counts only visible packages of repositories', function () {
    $this->withToken($this->token)
        ->getJson('/api/v1/organizations/acme/repositories')
        ->assertJsonPath('data.0.packagesCount', 1);

    $this->withToken($this->token)
        ->getJson("/api/v1/organizations/acme/repositories/{$this->repository->uuid}")
        ->assertJsonPath('packagesCount', 1);

    $this->withToken($this->token)
        ->postJson("/api/v1/organizations/acme/repositories/{$this->repository->uuid}/sync")
        ->assertJsonPath('packagesCount', 1);
});

it('counts only visible packages of mirrors', function () {
    $this->withToken($this->token)
        ->getJson('/api/v1/organizations/acme/mirrors')
        ->assertJsonPath('data.0.packagesCount', 1);

    $this->withToken($this->token)
        ->getJson("/api/v1/organizations/acme/mirrors/{$this->mirror->uuid}")
        ->assertJsonPath('packagesCount', 1);

    $this->withToken($this->token)
        ->postJson("/api/v1/organizations/acme/mirrors/{$this->mirror->uuid}/sync")
        ->assertJsonPath('packagesCount', 1);
});

it('refuses to delete a repository with packages hidden from the token', function () {
    $this->withToken($this->token)
        ->deleteJson("/api/v1/organizations/acme/repositories/{$this->repository->uuid}")
        ->assertForbidden()
        ->assertJsonPath('message', "This repository has packages you can't access, so it can't be deleted.");

    expect($this->repository->fresh())->not->toBeNull()
        ->and($this->hidden->fresh())->not->toBeNull();

    $this->fakePackageAccessResolver->hiddenPackageNames = ['vendor/hidden'];

    $this->withToken($this->token)
        ->deleteJson("/api/v1/organizations/acme/repositories/{$this->repository->uuid}")
        ->assertNoContent();
});

it('refuses package paths that would remove packages hidden from the token', function () {
    $this->withToken($this->token)
        ->patchJson("/api/v1/organizations/acme/repositories/{$this->repository->uuid}", ['package_paths' => ['packages/*']])
        ->assertForbidden()
        ->assertJsonPath('message', "These package paths would remove packages you can't access.");

    expect($this->repository->fresh()->package_paths)->toBeNull()
        ->and($this->hidden->fresh())->not->toBeNull()
        ->and($this->visible->fresh())->not->toBeNull();

    $this->fakePackageAccessResolver->hiddenPackageNames = ['vendor/hidden'];

    $this->withToken($this->token)
        ->patchJson("/api/v1/organizations/acme/repositories/{$this->repository->uuid}", ['package_paths' => ['packages/*']])
        ->assertOk();

    expect($this->hidden->fresh())->toBeNull();
});

it('refuses to delete the packages of a mirror when some are hidden from the token', function () {
    $this->withToken($this->token)
        ->deleteJson("/api/v1/organizations/acme/mirrors/{$this->mirror->uuid}?delete_packages=1")
        ->assertForbidden()
        ->assertJsonPath('message', "This mirror has packages you can't access, so they can't be deleted. Remove the mirror and keep its packages instead.");

    expect($this->mirror->fresh())->not->toBeNull()
        ->and(Package::query()->where('name', 'vendor/hidden')->exists())->toBeTrue();

    $this->withToken($this->token)
        ->deleteJson("/api/v1/organizations/acme/mirrors/{$this->mirror->uuid}")
        ->assertNoContent();

    expect(Package::query()->where('name', 'vendor/hidden')->exists())->toBeTrue();
});
