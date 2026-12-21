<?php

use App\Domains\Organization\Contracts\Enums\OrganizationRole;
use App\Domains\Organization\Services\OrganizationBadges;
use App\Models\Organization;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    // Start without anything that installed packages added.
    app()->instance(OrganizationBadges::class, new OrganizationBadges);

    $this->user = User::factory()->create();
    $this->first = Organization::factory()->create(['slug' => 'first', 'owner_uuid' => $this->user->uuid]);
    $this->second = Organization::factory()->create(['slug' => 'second', 'owner_uuid' => $this->user->uuid]);
    joinOrganization($this->first, $this->user, OrganizationRole::Owner);
    joinOrganization($this->second, $this->user, OrganizationRole::Owner);
});

function sharedOrganizationBadges(Assert $page): array
{
    return collect($page->toArray()['props']['auth']['organizations'])->pluck('badge', 'slug')->all();
}

it('shares no organization badges by default', function () {
    $this->actingAs($this->user)
        ->get('/organizations/first')
        ->assertInertia(fn (Assert $page) => expect(sharedOrganizationBadges($page))->toEqual(['first' => null, 'second' => null]));
});

it('shares the first badge a resolver returns for each organization', function () {
    app(OrganizationBadges::class)->add(fn (Organization $organization) => $organization->slug === 'first' ? 'Beta' : null);
    app(OrganizationBadges::class)->add(fn (Organization $organization) => 'Fallback');

    $this->actingAs($this->user)
        ->get('/organizations/first')
        ->assertInertia(fn (Assert $page) => expect(sharedOrganizationBadges($page))->toEqual(['first' => 'Beta', 'second' => 'Fallback']));
});

it('does not resolve badges for responses that are not pages', function () {
    $resolved = 0;
    app(OrganizationBadges::class)->add(function () use (&$resolved) {
        $resolved++;

        return null;
    });

    $this->actingAs($this->user)->get('/')->assertRedirect('/organizations/first');

    expect($resolved)->toBe(0);

    $this->actingAs($this->user)->get('/organizations/first')->assertOk();

    expect($resolved)->toBe(2);
});
