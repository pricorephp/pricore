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
