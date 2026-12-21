<?php

use App\Domains\Organization\Contracts\Enums\OrganizationRole;
use App\Models\Organization;
use App\Models\User;

// PostgreSQL throws when a uuid column is compared to a value that is not a uuid.

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->organization = Organization::factory()->create(['slug' => 'acme', 'owner_uuid' => $this->user->uuid]);
    joinOrganization($this->organization, $this->user, OrganizationRole::Owner);
});

it('answers 404 for a malformed uuid in a URL', function (string $path) {
    $this->actingAs($this->user)->get("/organizations/acme/{$path}")->assertNotFound();
})->with(['packages/not-a-uuid', 'repositories/not-a-uuid']);

it('reports a malformed uuid passed to a command as not found', function (string $command, array $arguments) {
    $this->artisan($command, $arguments)
        ->expectsOutputToContain('not found')
        ->assertFailed();
})->with([
    ['sync:mirror', ['mirror' => 'not-a-uuid']],
    ['sync:mirror', ['--organization' => 'missing']],
    ['pricore:backfill-readmes', ['--repository' => 'not-a-uuid']],
]);

it('reports a malformed uuid passed to token:create as not found', function (string $type, array $arguments) {
    $this->artisan('token:create', $arguments)
        ->expectsQuestion('Token type', $type)
        ->expectsOutputToContain('not found')
        ->assertFailed();
})->with([
    ['organization', ['--organization' => 'missing']],
    ['user', ['--user' => 'not-a-uuid']],
]);
