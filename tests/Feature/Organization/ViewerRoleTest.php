<?php

use App\Domains\Organization\Contracts\Enums\OrganizationRole;
use App\Domains\Token\Contracts\Enums\TokenScope;
use App\Models\AccessToken;
use App\Models\Organization;
use App\Models\OrganizationInvitation;
use App\Models\OrganizationUser;
use App\Models\Package;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Storage::fake('local');
    Queue::fake();

    $this->owner = User::factory()->create();
    $this->organization = Organization::factory()->create(['slug' => 'acme', 'owner_uuid' => $this->owner->uuid]);
    joinOrganization($this->organization, $this->owner, OrganizationRole::Owner);

    $this->viewer = User::factory()->create();
    joinOrganization($this->organization, $this->viewer, OrganizationRole::Viewer);

    $this->package = Package::factory()->forOrganization($this->organization)->artifact()->create(['name' => 'acme/library']);

    $this->makeUpload = function (): UploadedFile {
        $path = tempnam(sys_get_temp_dir(), 'pricore-upload-');
        createTestZip($path, ['composer.json' => json_encode(['name' => 'acme/library', 'version' => '1.0.0'])]);

        return new UploadedFile($path, 'library.zip', 'application/zip', null, true);
    };
});

it('offers the viewer role when inviting and changing members', function () {
    $this->actingAs($this->owner)
        ->get('/organizations/acme/settings/members')
        ->assertInertia(fn (Assert $page) => $page->where('roleOptions.viewer', 'Viewer'));

    $this->actingAs($this->owner)
        ->post('/organizations/acme/settings/members', ['email' => 'new@example.com', 'role' => 'viewer'])
        ->assertSessionHasNoErrors();

    expect(OrganizationInvitation::query()->where('email', 'new@example.com')->value('role'))->toBe(OrganizationRole::Viewer);
});

it('assigns the viewer role through the REST API', function () {
    $member = User::factory()->create();
    joinOrganization($this->organization, $member);
    $membership = OrganizationUser::query()->where('user_uuid', $member->uuid)->firstOrFail();

    $this->withToken(personalAccessToken($this->owner, [TokenScope::WriteMembers]))
        ->patchJson("/api/v1/organizations/acme/members/{$membership->uuid}", ['role' => 'viewer'])
        ->assertOk()
        ->assertJsonPath('role', 'viewer');
});

it('lets viewers see the organization like members', function () {
    $this->actingAs($this->viewer)->get('/organizations/acme')->assertOk();
    $this->actingAs($this->viewer)->get('/organizations/acme/packages')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('canUploadPackages', false));
    $this->actingAs($this->viewer)->get("/organizations/acme/packages/{$this->package->uuid}")->assertOk();
    $this->actingAs($this->viewer)->get('/organizations/acme/settings/general')->assertForbidden();
});

it('does not let viewers upload packages in the web interface', function () {
    $this->actingAs($this->viewer)
        ->post('/organizations/acme/packages/upload', ['archive' => ($this->makeUpload)()])
        ->assertForbidden();

    $this->actingAs($this->viewer)
        ->post("/organizations/acme/packages/{$this->package->uuid}/versions", ['archive' => ($this->makeUpload)()])
        ->assertForbidden();
});

it('lets viewers install packages with a personal token', function () {
    $this->withToken(personalAccessToken($this->viewer, [TokenScope::Composer]))
        ->getJson('/acme/packages.json')
        ->assertOk();
});

it('does not let a viewer publish with a personal token that can publish', function () {
    $plainToken = personalAccessToken($this->viewer, [TokenScope::Composer, TokenScope::WritePackages]);

    $this->withToken($plainToken)
        ->post('/acme/api/packages/upload', ['archive' => ($this->makeUpload)()])
        ->assertForbidden()
        ->assertJson(['message' => 'Viewers cannot publish packages.']);
});

it('only keeps the read scopes of a viewer token in that organization', function () {
    $plainToken = personalAccessToken($this->viewer);

    $this->withToken($plainToken)->getJson('/api/v1/organizations/acme')->assertOk();
    $this->withToken($plainToken)->getJson('/api/v1/organizations/acme/packages')->assertOk();

    $this->withToken($plainToken)
        ->postJson('/api/v1/organizations/acme/repositories', ['provider' => 'git', 'repo_identifier' => 'https://example.com/repo.git'])
        ->assertForbidden()
        ->assertJson(['message' => 'Insufficient token scope.']);

    $this->withToken($plainToken)
        ->deleteJson("/api/v1/organizations/acme/packages/{$this->package->uuid}")
        ->assertForbidden()
        ->assertJson(['message' => 'Insufficient token scope.']);

    expect($this->package->fresh())->not->toBeNull();
});

it('only clamps the token in organizations where its user is a viewer', function () {
    $otherOrganization = Organization::factory()->create(['owner_uuid' => $this->viewer->uuid]);
    joinOrganization($otherOrganization, $this->viewer, OrganizationRole::Owner);
    $member = User::factory()->create();
    joinOrganization($otherOrganization, $member);

    $this->withToken(personalAccessToken($this->viewer, [TokenScope::WriteMembers]))
        ->patchJson("/api/v1/organizations/{$otherOrganization->slug}/members/".OrganizationUser::query()->where('user_uuid', $member->uuid)->value('uuid'), ['role' => 'viewer'])
        ->assertOk();
});

it('checks scopes against the role of the token user per organization', function () {
    $accessToken = AccessToken::factory()->forUser($this->viewer)->withScopes(TokenScope::cases())->create();
    $otherOrganization = Organization::factory()->create();
    joinOrganization($otherOrganization, $this->viewer);

    expect($accessToken->hasScopeIn($this->organization, TokenScope::ReadPackages))->toBeTrue()
        ->and($accessToken->hasScopeIn($this->organization, TokenScope::Composer))->toBeTrue()
        ->and($accessToken->hasScopeIn($this->organization, TokenScope::WritePackages))->toBeFalse()
        ->and($accessToken->hasScopeIn($this->organization, TokenScope::DeletePackages))->toBeFalse()
        ->and($accessToken->hasScopeIn($otherOrganization, TokenScope::DeletePackages))->toBeTrue();
});

it('looks up the role of the token user once per organization', function () {
    $accessToken = AccessToken::factory()->forUser($this->viewer)->withScopes(TokenScope::cases())->create();
    $otherOrganization = Organization::factory()->create();
    joinOrganization($otherOrganization, $this->viewer);

    DB::enableQueryLog();

    expect($accessToken->hasAnyScopeIn($this->organization, TokenScope::WritePackages, TokenScope::DeletePackages, TokenScope::WriteRepositories))->toBeFalse()
        ->and($accessToken->hasAnyScopeIn($otherOrganization, TokenScope::WritePackages))->toBeTrue()
        ->and($accessToken->isReadOnlyIn($this->organization))->toBeTrue()
        ->and(DB::getQueryLog())->toHaveCount(2);
});

it('does not clamp organization tokens', function () {
    $accessToken = AccessToken::factory()->forOrganization($this->organization)->withScopes(TokenScope::cases())->create();

    expect($accessToken->hasScopeIn($this->organization, TokenScope::WritePackages))->toBeTrue();
});
