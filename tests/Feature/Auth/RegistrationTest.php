<?php

use Inertia\Testing\AssertableInertia as Assert;

test('registration screen can be rendered', function () {
    config()->set('fortify.sign_up_enabled', true);

    $response = $this->get(route('register'));

    $response->assertStatus(200);
});

test('registration screen uses the default text when none is configured', function () {
    config()->set('fortify.sign_up_enabled', true);
    config()->set('pricore.registration', (require config_path('pricore.php'))['registration']);

    $this->get(route('register'))->assertInertia(fn (Assert $page) => $page
        ->component('auth/register')
        ->where('copy', [
            'title' => null,
            'description' => null,
            'highlights' => [],
            'homeUrl' => null,
            'links' => [],
            'termsUrl' => null,
            'privacyUrl' => null,
        ]));
});

test('registration screen shows the configured text', function () {
    config()->set('fortify.sign_up_enabled', true);
    config()->set('pricore.registration', [
        'title' => 'Join the registry',
        'description' => 'It takes a minute.',
        'highlights' => ['Unlimited packages'],
        'home_url' => 'https://example.com',
        'links' => [['label' => 'Documentation', 'url' => 'https://example.com/docs']],
        'terms_url' => 'https://example.com/terms',
        'privacy_url' => 'https://example.com/privacy',
    ]);

    $this->get(route('register'))->assertInertia(fn (Assert $page) => $page
        ->where('copy.title', 'Join the registry')
        ->where('copy.description', 'It takes a minute.')
        ->where('copy.highlights', ['Unlimited packages'])
        ->where('copy.homeUrl', 'https://example.com')
        ->where('copy.links', [['label' => 'Documentation', 'url' => 'https://example.com/docs']])
        ->where('copy.termsUrl', 'https://example.com/terms')
        ->where('copy.privacyUrl', 'https://example.com/privacy'));
});

test('new users can register', function () {
    config()->set('fortify.sign_up_enabled', true);

    $response = $this->post(route('register.store'), [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('dashboard', absolute: false));
});

test('registration screen redirects to login when sign up is disabled', function () {
    config()->set('fortify.sign_up_enabled', false);

    $response = $this->get(route('register'));

    $response->assertRedirect(route('login'));
});

test('registration screen is accessible with invitation token when sign up is disabled', function () {
    config()->set('fortify.sign_up_enabled', false);

    $response = $this->withSession(['invitation_token' => 'test-token'])
        ->get(route('register'));

    $response->assertStatus(200);
});

test('new users cannot register when sign up is disabled', function () {
    config()->set('fortify.sign_up_enabled', false);

    $response = $this->post(route('register.store'), [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $response->assertStatus(403);
    $this->assertGuest();
});

test('new users can register with invitation token when sign up is disabled', function () {
    config()->set('fortify.sign_up_enabled', false);

    $response = $this->withSession(['invitation_token' => 'test-token'])
        ->post(route('register.store'), [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('dashboard', absolute: false));
});
