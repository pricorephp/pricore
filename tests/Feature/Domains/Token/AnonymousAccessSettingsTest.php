<?php

use App\Domains\Activity\Contracts\Enums\ActivityType;
use App\Domains\Organization\Contracts\Enums\OrganizationRole;
use App\Models\ActivityLog;
use App\Models\Organization;
use App\Models\User;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->organization = Organization::factory()->create(['owner_uuid' => $this->owner->uuid]);
    joinOrganization($this->organization, $this->owner, OrganizationRole::Owner);
});

it('lets an admin enable anonymous access', function () {
    $admin = User::factory()->create();
    joinOrganization($this->organization, $admin, OrganizationRole::Admin);

    $this->actingAs($admin)
        ->patch(route('organizations.settings.anonymous-access.update', $this->organization), [
            'anonymous_access_enabled' => true,
        ])
        ->assertRedirect();

    expect($this->organization->fresh()->anonymous_access_enabled)->toBeTrue();

    $activityLog = ActivityLog::query()->where('organization_uuid', $this->organization->uuid)->sole();
    expect($activityLog->type)->toBe(ActivityType::AnonymousAccessEnabled)
        ->and($activityLog->actor_uuid)->toBe($admin->uuid);
});

it('lets an admin disable anonymous access', function () {
    $this->organization->update(['anonymous_access_enabled' => true]);

    $this->actingAs($this->owner)
        ->patch(route('organizations.settings.anonymous-access.update', $this->organization), [
            'anonymous_access_enabled' => false,
        ])
        ->assertRedirect();

    expect($this->organization->fresh()->anonymous_access_enabled)->toBeFalse();
    expect(ActivityLog::query()->sole()->type)->toBe(ActivityType::AnonymousAccessDisabled);
});

it('does not record activity when nothing changes', function () {
    $this->actingAs($this->owner)
        ->patch(route('organizations.settings.anonymous-access.update', $this->organization), [
            'anonymous_access_enabled' => false,
        ])
        ->assertRedirect();

    expect(ActivityLog::query()->count())->toBe(0);
});

it('does not let members change anonymous access', function () {
    $member = User::factory()->create();
    joinOrganization($this->organization, $member, OrganizationRole::Member);

    $this->actingAs($member)
        ->patch(route('organizations.settings.anonymous-access.update', $this->organization), [
            'anonymous_access_enabled' => true,
        ])
        ->assertForbidden();

    expect($this->organization->fresh()->anonymous_access_enabled)->toBeFalse();
});

it('cannot be enabled when the instance turned it off', function () {
    config(['pricore.composer.anonymous_access_enabled' => false]);

    $this->actingAs($this->owner)
        ->patch(route('organizations.settings.anonymous-access.update', $this->organization), [
            'anonymous_access_enabled' => true,
        ])
        ->assertForbidden();

    expect($this->organization->fresh()->anonymous_access_enabled)->toBeFalse();
});

it('shows the setting on the tokens page', function (bool $available, bool $enabled) {
    config(['pricore.composer.anonymous_access_enabled' => $available]);
    $this->organization->update(['anonymous_access_enabled' => true]);

    $this->actingAs($this->owner)
        ->get(route('organizations.settings.tokens.index', $this->organization))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('organizations/settings/tokens')
            ->where('anonymousAccessAvailable', $available)
            ->where('organization.anonymousAccessEnabled', $enabled)
        );
})->with([
    'available' => [true, true],
    'turned off for the instance' => [false, false],
]);
