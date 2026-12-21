<?php

use App\Domains\Organization\Contracts\Enums\OrganizationRole;
use App\Domains\Scheduler\Actions\IsSchedulerMissingAction;
use App\Domains\Scheduler\Actions\RecordSchedulerHeartbeatAction;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia;

function schedulerMissing(): bool
{
    return app(IsSchedulerMissingAction::class)->handle();
}

beforeEach(function () {
    config(['pricore.scheduler.warn_when_missing' => true]);
});

it('is not missing while the scheduler records heartbeats', function () {
    app(RecordSchedulerHeartbeatAction::class)->handle();

    $this->travel(9)->minutes();
    expect(schedulerMissing())->toBeFalse();

    app(RecordSchedulerHeartbeatAction::class)->handle();
    $this->travel(9)->minutes();
    expect(schedulerMissing())->toBeFalse();
});

it('is missing when the last heartbeat is more than ten minutes old', function () {
    app(RecordSchedulerHeartbeatAction::class)->handle();

    $this->travel(11)->minutes();

    expect(schedulerMissing())->toBeTrue();
});

it('reads a heartbeat the cache returns as a string', function () {
    Cache::forever(RecordSchedulerHeartbeatAction::HEARTBEAT_KEY, (string) now()->getTimestamp());

    $this->travel(11)->minutes();

    expect(schedulerMissing())->toBeTrue();
});

it('waits ten minutes before reporting a heartbeat that never arrived', function () {
    expect(schedulerMissing())->toBeFalse();

    $this->travel(9)->minutes();
    expect(schedulerMissing())->toBeFalse();

    $this->travel(2)->minutes();
    expect(schedulerMissing())->toBeTrue();
});

it('is not missing right after the cache is cleared', function () {
    app(RecordSchedulerHeartbeatAction::class)->handle();
    $this->travel(1)->hour();

    Cache::flush();

    expect(schedulerMissing())->toBeFalse();
});

it('forgets an earlier miss once a heartbeat arrives', function () {
    schedulerMissing();
    $this->travel(1)->hour();
    app(RecordSchedulerHeartbeatAction::class)->handle();

    Cache::forget(RecordSchedulerHeartbeatAction::HEARTBEAT_KEY);

    expect(schedulerMissing())->toBeFalse();
});

it('is never missing when the warning is turned off', function () {
    config(['pricore.scheduler.warn_when_missing' => false]);
    app(RecordSchedulerHeartbeatAction::class)->handle();

    $this->travel(1)->hour();

    expect(schedulerMissing())->toBeFalse();
});

it('records a heartbeat every minute', function () {
    $this->artisan('schedule:list')->expectsOutputToContain('scheduler-heartbeat')->assertSuccessful();
});

it('warns organization owners and admins, not members', function (OrganizationRole $role, bool $warned) {
    $user = User::factory()->create();
    $organization = Organization::factory()->create();
    joinOrganization($organization, $user, $role);

    schedulerMissing();
    $this->travel(11)->minutes();

    $this->actingAs($user)
        ->get(route('organizations.show', $organization))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('schedulerMissing', $warned));
})->with([
    'owner' => [OrganizationRole::Owner, true],
    'admin' => [OrganizationRole::Admin, true],
    'member' => [OrganizationRole::Member, false],
]);

it('does not warn while the scheduler is running', function () {
    $user = User::factory()->create();
    $organization = Organization::factory()->create();
    joinOrganization($organization, $user, OrganizationRole::Owner);

    app(RecordSchedulerHeartbeatAction::class)->handle();

    $this->actingAs($user)
        ->get(route('organizations.show', $organization))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('schedulerMissing', false));
});
