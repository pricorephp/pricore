<?php

use App\Domains\Organization\Contracts\Enums\OrganizationRole;
use App\Domains\Organization\Services\OrganizationSettingsNavigation;
use App\Models\Organization;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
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
            ['group' => 'Security', 'title' => 'Sign-in', 'href' => '/organizations/acme/settings/sign-in', 'icon' => 'lock'],
            ['group' => 'Extras', 'title' => 'Reports', 'href' => '/organizations/acme/settings/reports', 'icon' => 'scroll-text'],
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

it('shares nothing outside an organization', function () {
    app(OrganizationSettingsNavigation::class)->add('Organization', 'Extra', 'extra', 'building');

    $this->actingAs($this->owner)
        ->get('/settings/profile')
        ->assertInertia(fn (Assert $page) => $page->where('organizationSettingsNavigation', []));
});
