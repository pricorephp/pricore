<?php

use App\Domains\Organization\Contracts\Enums\OrganizationRole;
use App\Domains\Token\Contracts\Enums\TokenScope;
use App\Models\Mirror;
use App\Models\Organization;
use App\Models\Package;
use App\Models\User;

use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\assertDatabaseMissing;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->organization = Organization::factory()->create(['owner_uuid' => $this->user->uuid]);
    joinOrganization($this->organization, $this->user, OrganizationRole::Owner);

    $this->mirror = Mirror::factory()->create(['organization_uuid' => $this->organization->uuid]);
    $this->package = Package::factory()->withoutRepository()->create([
        'organization_uuid' => $this->organization->uuid,
        'mirror_uuid' => $this->mirror->uuid,
    ]);

    $this->url = "/api/v1/organizations/{$this->organization->slug}/mirrors/{$this->mirror->uuid}";
});

it('keeps the packages of a deleted mirror by default', function () {
    $token = personalAccessToken($this->user, [TokenScope::DeleteMirrors]);

    $this->withToken($token)->deleteJson($this->url)->assertNoContent();

    assertDatabaseMissing('mirrors', ['uuid' => $this->mirror->uuid]);
    assertDatabaseHas('packages', ['uuid' => $this->package->uuid, 'mirror_uuid' => null]);
});

it('deletes the packages of a mirror along with it when asked', function () {
    $token = personalAccessToken($this->user, [TokenScope::DeleteMirrors, TokenScope::DeletePackages]);

    $this->withToken($token)->deleteJson($this->url, ['delete_packages' => true])->assertNoContent();

    assertDatabaseMissing('mirrors', ['uuid' => $this->mirror->uuid]);
    assertDatabaseMissing('packages', ['uuid' => $this->package->uuid]);
});

it('requires the delete packages scope to delete the packages of a mirror', function () {
    $token = personalAccessToken($this->user, [TokenScope::DeleteMirrors]);

    $this->withToken($token)->deleteJson($this->url, ['delete_packages' => true])->assertForbidden();

    assertDatabaseHas('mirrors', ['uuid' => $this->mirror->uuid]);
    assertDatabaseHas('packages', ['uuid' => $this->package->uuid]);
});

it('accepts delete_packages as a query string value', function (string $value, bool $packageDeleted) {
    $token = personalAccessToken($this->user, [TokenScope::DeleteMirrors, TokenScope::DeletePackages]);

    $this->withToken($token)->deleteJson("{$this->url}?delete_packages={$value}")->assertNoContent();

    assertDatabaseMissing('mirrors', ['uuid' => $this->mirror->uuid]);

    $packageDeleted
        ? assertDatabaseMissing('packages', ['uuid' => $this->package->uuid])
        : assertDatabaseHas('packages', ['uuid' => $this->package->uuid]);
})->with([
    'true' => ['true', true],
    'false' => ['false', false],
    '1' => ['1', true],
]);
