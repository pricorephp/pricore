<?php

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Notification;

test('reset password link screen can be rendered', function () {
    $response = $this->get(route('password.request'));

    $response->assertStatus(200);
});

test('reset password screen can be rendered', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) {
        $response = $this->get(route('password.reset', $notification->token));

        $response->assertStatus(200);

        return true;
    });
});

test('password can be reset with valid token', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
        $response = $this->post(route('password.update'), [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('login'));

        return true;
    });
});

test('reset link uses the application url instead of the request host', function (string $root, array $headers) {
    Notification::fake();
    config(['trustedproxy.proxies' => '*']);

    $user = User::factory()->create();

    $this->withHeaders($headers)
        ->post("{$root}/forgot-password", ['email' => $user->email])
        ->assertSessionHasNoErrors();

    expect(request()->getHost())->toBe('evil.example');

    Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user) {
        expect($notification->toMail($user)->actionUrl)
            ->toStartWith(rtrim(config('app.url'), '/').'/reset-password/')
            ->not->toContain('evil.example');

        return true;
    });
})->with([
    'host header' => ['http://evil.example', []],
    'forwarded host from a trusted proxy' => ['http://pricore.example', ['X-Forwarded-Host' => 'evil.example']],
]);
