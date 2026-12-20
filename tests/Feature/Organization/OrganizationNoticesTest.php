<?php

use App\Domains\Organization\Contracts\Data\OrganizationNoticeData;
use App\Domains\Organization\Contracts\Enums\OrganizationNoticeTone;
use App\Domains\Organization\Contracts\Enums\OrganizationRole;
use App\Domains\Organization\Services\OrganizationNotices;
use App\Models\Organization;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    // Start without anything that installed packages added.
    app()->instance(OrganizationNotices::class, new OrganizationNotices);

    $this->owner = User::factory()->create();
    $this->organization = Organization::factory()->create(['slug' => 'acme', 'owner_uuid' => $this->owner->uuid]);
    joinOrganization($this->organization, $this->owner, OrganizationRole::Owner);
});

it('shares no notices by default', function () {
    $this->actingAs($this->owner)
        ->get('/organizations/acme')
        ->assertInertia(fn (Assert $page) => $page->where('organizationNotices', []));
});

it('shares the notices that apply to the organization and user', function () {
    app(OrganizationNotices::class)->add(fn (Organization $organization, User $user) => new OrganizationNoticeData(
        message: "Maintenance for {$organization->name} tonight.",
        tone: OrganizationNoticeTone::Warning,
        actionLabel: 'Read more',
        actionUrl: 'https://example.com/maintenance',
    ));
    app(OrganizationNotices::class)->add(fn (Organization $organization, User $user) => null);

    $this->actingAs($this->owner)
        ->get('/organizations/acme/settings/general')
        ->assertInertia(fn (Assert $page) => $page->where('organizationNotices', [[
            'message' => "Maintenance for {$this->organization->name} tonight.",
            'tone' => 'warning',
            'actionLabel' => 'Read more',
            'actionUrl' => 'https://example.com/maintenance',
        ]]));
});

it('shares no notices outside an organization', function () {
    app(OrganizationNotices::class)->add(fn () => new OrganizationNoticeData(message: 'Hello'));

    $this->actingAs($this->owner)
        ->get('/settings/profile')
        ->assertInertia(fn (Assert $page) => $page->where('organizationNotices', []));
});
