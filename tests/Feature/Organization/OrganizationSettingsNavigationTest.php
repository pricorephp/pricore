<?php

use App\Domains\Organization\Contracts\Enums\OrganizationRole;
use App\Domains\Organization\Services\OrganizationSettingsNavigation;
use App\Models\Organization;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    // Start without anything that installed packages added.
    app()->instance(OrganizationSettingsNavigation::class, new OrganizationSettingsNavigation);

    $this->owner = User::factory()->create();
    $this->organization = Organization::factory()->create(['slug' => 'acme', 'owner_uuid' => $this->owner->uuid]);
    joinOrganization($this->organization, $this->owner, OrganizationRole::Owner);
});

it('shares no extra settings pages by default', function () {
    $this->actingAs($this->owner)
        ->get('/organizations/acme/settings/general')
        ->assertInertia(fn (Assert $page) => $page->where('organizationSettingsNavigation', []));
});

it('shares the settings pages added by installed packages', function () {
    app(OrganizationSettingsNavigation::class)->add('Security', 'Sign-in', '/sign-in/', 'lock');
    app(OrganizationSettingsNavigation::class)->add('Extras', 'Reports', 'reports', 'scroll-text');

    $this->actingAs($this->owner)
        ->get('/organizations/acme/settings/general')
        ->assertInertia(fn (Assert $page) => $page->where('organizationSettingsNavigation', [
            ['group' => 'Security', 'title' => 'Sign-in', 'href' => '/organizations/acme/settings/sign-in', 'icon' => 'lock', 'badge' => null],
            ['group' => 'Extras', 'title' => 'Reports', 'href' => '/organizations/acme/settings/reports', 'icon' => 'scroll-text', 'badge' => null],
        ]));
});

it('only shares the pages that are visible to the user in the organization', function () {
    $member = User::factory()->create();
    joinOrganization($this->organization, $member);

    app(OrganizationSettingsNavigation::class)->add(
        'Organization',
        'Owners only',
        'owners',
        'building',
        fn (Organization $organization, User $user) => $organization->owner_uuid === $user->uuid,
    );

    $this->actingAs($this->owner)
        ->get('/organizations/acme')
        ->assertInertia(fn (Assert $page) => $page->has('organizationSettingsNavigation', 1));

    $this->actingAs($member)
        ->get('/organizations/acme')
        ->assertInertia(fn (Assert $page) => $page->where('organizationSettingsNavigation', []));
});

it('shares the badge of a settings page for the organization and user', function () {
    app(OrganizationSettingsNavigation::class)->add(
        group: 'Extras',
        title: 'Reports',
        path: 'reports',
        icon: 'scroll-text',
        badge: fn (Organization $organization, User $user) => $organization->slug === 'acme' && $user->is($this->owner) ? 'New' : null,
    );

    $this->actingAs($this->owner)
        ->get('/organizations/acme/settings/general')
        ->assertInertia(fn (Assert $page) => $page->where('organizationSettingsNavigation.0.badge', 'New'));

    $admin = User::factory()->create();
    joinOrganization($this->organization, $admin, OrganizationRole::Admin);

    $this->actingAs($admin)
        ->get('/organizations/acme/settings/general')
        ->assertInertia(fn (Assert $page) => $page->where('organizationSettingsNavigation.0.badge', null));
});

it('shares nothing outside an organization', function () {
    app(OrganizationSettingsNavigation::class)->add('Organization', 'Extra', 'extra', 'building');

    $this->actingAs($this->owner)
        ->get('/settings/profile')
        ->assertInertia(fn (Assert $page) => $page->where('organizationSettingsNavigation', []));
});
