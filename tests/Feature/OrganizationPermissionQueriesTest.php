<?php

use App\Domains\Organization\Contracts\Data\OrganizationPermissionsData;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

it('renders navigation permissions from the current memberships in one query', function () {
    $user = User::factory()->create();
    $roles = ['owner', 'admin', 'member', 'viewer'];
    foreach ($roles as $role) {
        $organization = Organization::factory()->create(['owner_uuid' => $role === 'owner' ? $user->uuid : User::factory()]);
        $organization->members()->attach($user->uuid, ['uuid' => Str::uuid(), 'role' => $role]);
    }

    DB::enableQueryLog();
    $organizations = $user->organizations()->get();
    foreach ($organizations as $organization) {
        $permissions = OrganizationPermissionsData::fromUserAndOrganization($user, $organization);
        $role = $organization->pivot->role->value;
        $manage = in_array($role, ['owner', 'admin'], true);
        expect($permissions->canViewSettings)->toBe($manage)
            ->and($permissions->canManageMembers)->toBe($manage)
            ->and($permissions->canManageRepository)->toBe($manage)
            ->and($permissions->canUpdateSlug)->toBe($role === 'owner')
            ->and($permissions->canDeleteOrganization)->toBe($role === 'owner');
    }
    expect($organizations)->toHaveCount(4)->and(DB::getQueryLog())->toHaveCount(1);
});

it('preserves gate overrides and checks the live role for subsequent actions', function () {
    $user = User::factory()->create();
    $organization = Organization::factory()->create();
    $organization->members()->attach($user->uuid, ['uuid' => Str::uuid(), 'role' => 'admin']);
    $loaded = $user->organizations()->firstOrFail();
    Gate::before(fn (User $actor, string $ability) => $ability === 'manageMembers' ? false : null);
    $permissions = OrganizationPermissionsData::fromUserAndOrganization($user, $loaded);
    expect($permissions->canManageMembers)->toBeFalse()->and($permissions->canManageRepository)->toBeTrue();

    $organization->members()->updateExistingPivot($user->uuid, ['role' => 'viewer']);
    expect($user->can('deleteRepository', $loaded))->toBeFalse()
        ->and($user->can('viewSettings', $loaded))->toBeFalse()
        ->and(OrganizationPermissionsData::fromUserAndOrganization(User::factory()->create(), $loaded)->canManageRepository)->toBeFalse();
});
