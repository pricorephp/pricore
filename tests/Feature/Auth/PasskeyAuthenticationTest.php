<?php

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Fakes\FakePasskeyAuthenticator;

test('login screen enables passkeys', function () {
    $this->get(route('login'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('auth/login')
            ->where('passkeysEnabled', true)
        );
});

test('users can sign in with a passkey without a two factor challenge', function () {
    $user = User::factory()->create();
    $fakePasskeyAuthenticator = new FakePasskeyAuthenticator;
    $passkey = $fakePasskeyAuthenticator->register($user);

    $options = $this->getJson(route('passkey.login-options'))
        ->assertOk()
        ->json('options');

    $this->postJson(route('passkey.login'), [
        'credential' => $fakePasskeyAuthenticator->assert($options, $user->getPasskeyUserHandle()),
        'remember' => true,
    ])
        ->assertOk()
        ->assertJson(['redirect' => url('/')]);

    $this->assertAuthenticatedAs($user);
    expect($user->hasEnabledTwoFactorAuthentication())->toBeTrue()
        ->and($passkey->refresh()->last_used_at)->not->toBeNull();
});

test('confirm password screen offers passkeys to users that have one', function () {
    $user = User::factory()->create();
    (new FakePasskeyAuthenticator)->register($user);

    $this->actingAs($user)
        ->get(route('password.confirm'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('auth/confirm-password')
            ->where('hasPasskeys', true)
        );
});

test('users can confirm their password with a passkey', function () {
    $user = User::factory()->create();
    $fakePasskeyAuthenticator = new FakePasskeyAuthenticator;
    $fakePasskeyAuthenticator->register($user);

    $options = $this->actingAs($user)
        ->getJson(route('passkey.confirm-options'))
        ->assertOk()
        ->json('options');

    $this->postJson(route('passkey.confirm'), [
        'credential' => $fakePasskeyAuthenticator->assert($options, $user->getPasskeyUserHandle()),
    ])->assertOk();

    expect(session('auth.password_confirmed_at'))->not->toBeNull();
});

test('users can not confirm their password with another users passkey', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $fakePasskeyAuthenticator = new FakePasskeyAuthenticator;
    $fakePasskeyAuthenticator->register($otherUser);

    $options = $this->actingAs($user)
        ->getJson(route('passkey.confirm-options'))
        ->json('options');

    $this->postJson(route('passkey.confirm'), [
        'credential' => $fakePasskeyAuthenticator->assert($options, $otherUser->getPasskeyUserHandle()),
    ])->assertUnprocessable();

    expect(session('auth.password_confirmed_at'))->toBeNull();
});
