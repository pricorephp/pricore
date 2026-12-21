<?php

use App\Models\Organization;
use App\Models\User;

test('guests are redirected to the login page', function () {
    $this->get(route('dashboard'))->assertRedirect(route('login'));
});

test('authenticated users can visit the dashboard', function () {
    $this->actingAs($user = User::factory()->create());

    $this->get(route('dashboard'))->assertOk();
});

test('the dashboard opens the last visited organization before ones never visited', function () {
    $user = User::factory()->create();
    [$visited, $neverVisited] = Organization::factory()->count(2)->create(['owner_uuid' => $user->uuid]);
    joinOrganization($neverVisited, $user);
    joinOrganization($visited, $user);
    $user->organizations()->updateExistingPivot($visited->uuid, ['last_accessed_at' => now()->subDay()]);

    $this->actingAs($user)->get('/')->assertRedirect("/organizations/{$visited->slug}");
});
