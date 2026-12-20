<?php

use App\Domains\Auth\Contracts\Interfaces\LoginRedirectorInterface;
use App\Domains\Auth\Services\NullLoginRedirector;
use App\Models\User;
use App\Providers\AppServiceProvider;
use Illuminate\Http\Request;
use Inertia\Testing\AssertableInertia as Assert;

function askForEmailFirst(): void
{
    app()->instance(LoginRedirectorInterface::class, new class implements LoginRedirectorInterface
    {
        public function asksForEmailFirst(): bool
        {
            return true;
        }

        public function redirectFor(string $email, Request $request): ?string
        {
            return str_ends_with($email, '@redirected.test') ? 'https://login.example.com/start' : null;
        }
    });
}

test('the login page asks for the password right away by default', function () {
    expect(app(LoginRedirectorInterface::class))->toBeInstanceOf(NullLoginRedirector::class);

    $this->get(route('login'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('auth/login')
            ->where('emailFirst', false)
            ->where('email', null)
        );

    $this->post(route('login.email'), ['email' => 'user@example.com'])->assertNotFound();
});

test('a login redirector bound by an installed package is kept', function () {
    $loginRedirector = new class extends NullLoginRedirector {};
    app()->instance(LoginRedirectorInterface::class, $loginRedirector);

    (new AppServiceProvider(app()))->register();

    expect(app(LoginRedirectorInterface::class))->toBe($loginRedirector);
});

test('the login page asks for the email address first when the redirector wants it', function () {
    askForEmailFirst();

    $this->get(route('login'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('emailFirst', true)
            ->where('email', null)
        );
});

test('the email step sends the user to the redirect url', function () {
    askForEmailFirst();

    $this->post(route('login.email'), ['email' => 'jane@redirected.test'])
        ->assertRedirect('https://login.example.com/start');

    $this->withHeaders(['X-Inertia' => 'true'])
        ->post(route('login.email'), ['email' => 'jane@redirected.test'])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', 'https://login.example.com/start');

    $this->assertGuest();
});

test('the email step continues with the password when there is no redirect', function () {
    askForEmailFirst();

    $this->post(route('login.email'), ['email' => 'jane@example.com'])
        ->assertRedirect(route('login'));

    $this->get(route('login'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('emailFirst', true)
            ->where('email', 'jane@example.com')
        );
});

test('the email step validates the email address', function () {
    askForEmailFirst();

    $this->post(route('login.email'), ['email' => 'not-an-email'])
        ->assertSessionHasErrors('email');
});

test('the password step keeps the email address after a failed attempt', function () {
    askForEmailFirst();
    $user = User::factory()->create();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'wrong-password'])
        ->assertSessionHasErrors('email');

    $this->get(route('login'))
        ->assertInertia(fn (Assert $page) => $page->where('email', $user->email));
});

test('users can log in with their password when the email is asked for first', function () {
    askForEmailFirst();
    $user = User::factory()->withoutTwoFactor()->create();

    $this->post(route('login.email'), ['email' => $user->email]);

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('dashboard', absolute: false));

    $this->assertAuthenticatedAs($user);
});

test('the email step is rate limited', function () {
    askForEmailFirst();

    foreach (range(1, 10) as $attempt) {
        $this->post(route('login.email'), ['email' => "user{$attempt}@example.com"]);
    }

    $this->post(route('login.email'), ['email' => 'user@example.com'])->assertTooManyRequests();
});

test('the redirect is advisory and does not block the password login', function () {
    askForEmailFirst();
    $user = User::factory()->withoutTwoFactor()->create(['email' => 'jane@redirected.test']);

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('dashboard', absolute: false));

    $this->assertAuthenticatedAs($user);
});
