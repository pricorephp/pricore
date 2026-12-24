<?php

use App\Domains\Auth\Contracts\Enums\GitHubOAuthIntent;
use App\Models\User;
use App\Models\UserGitCredential;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Event;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GithubProvider;

uses()->group('auth', 'github');

function mockSocialiteUser(array $attributes = []): SocialiteUser
{
    $defaults = [
        'id' => '12345678',
        'name' => 'John Doe',
        'email' => 'john@example.com',
        'nickname' => 'johndoe',
        'avatar' => 'https://avatars.githubusercontent.com/u/12345678',
        'token' => 'gho_test_token_abc123',
        'refresh_token' => null,
        'expires_in' => null,
    ];

    $data = array_merge($defaults, $attributes);

    $socialiteUser = Mockery::mock(SocialiteUser::class);
    $socialiteUser->shouldReceive('getId')->andReturn($data['id']);
    $socialiteUser->shouldReceive('getName')->andReturn($data['name']);
    $socialiteUser->shouldReceive('getEmail')->andReturn($data['email']);
    $socialiteUser->shouldReceive('getNickname')->andReturn($data['nickname']);
    $socialiteUser->shouldReceive('getAvatar')->andReturn($data['avatar']);
    $socialiteUser->token = $data['token'];
    $socialiteUser->refreshToken = $data['refresh_token'];
    $socialiteUser->expiresIn = $data['expires_in'];

    return $socialiteUser;
}

function mockSocialiteCallback(SocialiteUser $user): void
{
    $provider = Mockery::mock(GithubProvider::class);
    $provider->shouldReceive('user')->andReturn($user);

    Socialite::shouldReceive('driver')->with('github')->andReturn($provider);
}

function mockSocialiteRedirect(string $expectedUrl = 'https://github.com/login/oauth/authorize'): void
{
    $provider = Mockery::mock(GithubProvider::class);
    $provider->shouldReceive('scopes')->andReturnSelf();
    $provider->shouldReceive('redirect')->andReturn(redirect($expectedUrl));

    Socialite::shouldReceive('driver')->with('github')->andReturn($provider);
}

test('redirect sends user to GitHub with only user:email scope', function () {
    $provider = Mockery::mock(GithubProvider::class);
    $provider->shouldReceive('scopes')
        ->once()
        ->with(['user:email'])
        ->andReturnSelf();
    $provider->shouldReceive('redirect')
        ->once()
        ->andReturn(redirect('https://github.com/login/oauth/authorize'));

    Socialite::shouldReceive('driver')->with('github')->andReturn($provider);

    $response = $this->get(route('auth.github.redirect'));

    $response->assertRedirect();
    $response->assertSessionHas('github_oauth_intent', GitHubOAuthIntent::Login);
});

test('callback creates new user from GitHub', function () {
    config()->set('fortify.sign_up_enabled', true);

    $socialiteUser = mockSocialiteUser();
    mockSocialiteCallback($socialiteUser);

    $response = $this->withSession(['github_oauth_intent' => GitHubOAuthIntent::Login])
        ->get(route('auth.github.callback'));

    $response->assertRedirect(route('dashboard'));
    $response->assertSessionHas('analytics', [
        'event' => 'sign_up',
        'method' => 'github',
    ]);
    $this->assertAuthenticated();

    $user = User::where('email', 'john@example.com')->first();
    expect($user)->not->toBeNull()
        ->and($user->github_id)->toBe('12345678')
        ->and($user->github_nickname)->toBe('johndoe')
        ->and($user->avatar_url)->toBe('https://avatars.githubusercontent.com/u/12345678')
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->password)->toBeNull();
});

test('callback logs in existing user matched by github_id', function () {
    $user = User::factory()->withoutTwoFactor()->withGitHub()->create([
        'github_id' => '12345678',
    ]);

    $socialiteUser = mockSocialiteUser(['id' => '12345678', 'token' => 'gho_new_token']);
    mockSocialiteCallback($socialiteUser);

    $response = $this->get(route('auth.github.callback'));

    $response->assertRedirect(route('dashboard'));
    $this->assertAuthenticatedAs($user);

    $user->refresh();
    expect($user->github_token)->toBe('gho_new_token');
});

test('callback links GitHub account to existing user matched by email', function () {
    $user = User::factory()->withoutTwoFactor()->create(['email' => 'john@example.com']);

    expect($user->github_id)->toBeNull();

    $socialiteUser = mockSocialiteUser(['email' => 'john@example.com']);
    mockSocialiteCallback($socialiteUser);

    $response = $this->get(route('auth.github.callback'));

    $response->assertRedirect(route('dashboard'));
    $this->assertAuthenticatedAs($user);

    $user->refresh();
    expect($user->github_id)->toBe('12345678')
        ->and($user->github_nickname)->toBe('johndoe');
});

test('callback does not link GitHub account to existing user with an unverified email', function () {
    $user = User::factory()->withoutTwoFactor()->unverified()->create(['email' => 'john@example.com']);

    $socialiteUser = mockSocialiteUser(['email' => 'john@example.com']);
    mockSocialiteCallback($socialiteUser);

    $response = $this->get(route('auth.github.callback'));

    $response->assertRedirect(route('login'));
    $response->assertSessionHas('error');
    $this->assertGuest();

    $user->refresh();
    expect($user->github_id)->toBeNull()
        ->and($user->github_token)->toBeNull()
        ->and(User::count())->toBe(1);
});

test('callback handles null email gracefully', function () {
    $socialiteUser = mockSocialiteUser(['email' => null]);
    mockSocialiteCallback($socialiteUser);

    $response = $this->get(route('auth.github.callback'));

    $response->assertRedirect(route('login'));
    $response->assertSessionHas('error');
    $this->assertGuest();
});

test('callback handles GitHub authentication failure', function () {
    $provider = Mockery::mock(GithubProvider::class);
    $provider->shouldReceive('user')->andThrow(new Exception('OAuth failed'));

    Socialite::shouldReceive('driver')->with('github')->andReturn($provider);

    $response = $this->get(route('auth.github.callback'));

    $response->assertRedirect(route('login'));
    $response->assertSessionHas('error');
    $this->assertGuest();
});

test('callback handles GitHub authentication failure during connect', function () {
    $user = User::factory()->create();

    $provider = Mockery::mock(GithubProvider::class);
    $provider->shouldReceive('user')->andThrow(new Exception('OAuth failed'));

    Socialite::shouldReceive('driver')->with('github')->andReturn($provider);

    $response = $this->actingAs($user)
        ->withSession(['github_oauth_intent' => GitHubOAuthIntent::Connect])
        ->get(route('auth.github.callback'));

    $response->assertRedirect(route('settings.git-credentials'));
    $response->assertSessionHas('error');
});

test('callback updates GitHub token on subsequent logins', function () {
    $user = User::factory()->withGitHub()->create([
        'github_id' => '12345678',
        'github_token' => 'gho_old_token',
    ]);

    $socialiteUser = mockSocialiteUser(['id' => '12345678', 'token' => 'gho_new_token']);
    mockSocialiteCallback($socialiteUser);

    $this->get(route('auth.github.callback'));

    $user->refresh();
    expect($user->github_token)->toBe('gho_new_token');
});

test('callback sets email_verified_at for new GitHub users', function () {
    config()->set('fortify.sign_up_enabled', true);

    $socialiteUser = mockSocialiteUser();
    mockSocialiteCallback($socialiteUser);

    $this->get(route('auth.github.callback'));

    $user = User::where('email', 'john@example.com')->first();
    expect($user->email_verified_at)->not->toBeNull();
});

test('OAuth-only users have null password', function () {
    config()->set('fortify.sign_up_enabled', true);

    $socialiteUser = mockSocialiteUser();
    mockSocialiteCallback($socialiteUser);

    $this->get(route('auth.github.callback'));

    $user = User::where('email', 'john@example.com')->first();
    expect($user->getAttributes()['password'])->toBeNull();
});

test('callback does not overwrite elevated git credentials on login', function () {
    $user = User::factory()->withGitHub()->create([
        'github_id' => '12345678',
    ]);

    $credential = UserGitCredential::factory()->github()->create([
        'user_uuid' => $user->uuid,
        'credentials' => ['token' => 'gho_elevated_repo_token'],
    ]);

    $socialiteUser = mockSocialiteUser(['id' => '12345678', 'token' => 'gho_login_only_token']);
    mockSocialiteCallback($socialiteUser);

    $this->get(route('auth.github.callback'));

    $credential->refresh();
    expect($credential->credentials['token'])->toBe('gho_elevated_repo_token');
});

test('callback uses nickname as name when GitHub name is null', function () {
    config()->set('fortify.sign_up_enabled', true);

    $socialiteUser = mockSocialiteUser(['name' => null, 'nickname' => 'johndoe']);
    mockSocialiteCallback($socialiteUser);

    $this->get(route('auth.github.callback'));

    $user = User::where('email', 'john@example.com')->first();
    expect($user->name)->toBe('johndoe');
});

test('callback blocks new GitHub user when sign up is disabled', function () {
    config()->set('fortify.sign_up_enabled', false);

    $socialiteUser = mockSocialiteUser();
    mockSocialiteCallback($socialiteUser);

    $response = $this->withSession(['github_oauth_intent' => GitHubOAuthIntent::Login])
        ->get(route('auth.github.callback'));

    $response->assertRedirect(route('login'));
    $response->assertSessionHas('error', 'Registration is currently closed. You need an invitation to create an account.');
    $this->assertGuest();

    expect(User::where('email', 'john@example.com')->exists())->toBeFalse();
});

test('callback allows new GitHub user with invitation token when sign up is disabled', function () {
    config()->set('fortify.sign_up_enabled', false);

    $socialiteUser = mockSocialiteUser();
    mockSocialiteCallback($socialiteUser);

    $response = $this->withSession([
        'github_oauth_intent' => GitHubOAuthIntent::Login,
        'invitation_token' => 'test-token',
    ])->get(route('auth.github.callback'));

    $response->assertRedirect(route('dashboard'));
    $this->assertAuthenticated();

    expect(User::where('email', 'john@example.com')->exists())->toBeTrue();
});

test('callback allows existing GitHub user login when sign up is disabled', function () {
    config()->set('fortify.sign_up_enabled', false);

    $user = User::factory()->withoutTwoFactor()->withGitHub()->create([
        'github_id' => '12345678',
    ]);

    $socialiteUser = mockSocialiteUser(['id' => '12345678']);
    mockSocialiteCallback($socialiteUser);

    $response = $this->get(route('auth.github.callback'));

    $response->assertRedirect(route('dashboard'));
    $this->assertAuthenticatedAs($user);
});

test('connect route requires authentication', function () {
    $response = $this->get(route('settings.github.connect'));

    $response->assertRedirect(route('login'));
});

test('connect route redirects to GitHub with repo scope', function () {
    $user = User::factory()->create();

    $provider = Mockery::mock(GithubProvider::class);
    $provider->shouldReceive('scopes')
        ->once()
        ->with(['repo', 'read:org'])
        ->andReturnSelf();
    $provider->shouldReceive('redirect')
        ->once()
        ->andReturn(redirect('https://github.com/login/oauth/authorize'));

    Socialite::shouldReceive('driver')->with('github')->andReturn($provider);

    $response = $this->actingAs($user)
        ->get(route('settings.github.connect'));

    $response->assertRedirect();
    $response->assertSessionHas('github_oauth_intent', GitHubOAuthIntent::Connect);
});

test('connect callback creates git credential for user', function () {
    $user = User::factory()->withGitHub()->create();

    $socialiteUser = mockSocialiteUser(['id' => $user->github_id, 'token' => 'gho_elevated_token']);
    mockSocialiteCallback($socialiteUser);

    $response = $this->actingAs($user)
        ->withSession(['github_oauth_intent' => GitHubOAuthIntent::Connect])
        ->get(route('auth.github.callback'));

    $response->assertRedirect(route('settings.git-credentials'));
    $response->assertSessionHas('status', 'GitHub credentials connected successfully.');

    $credential = UserGitCredential::where('user_uuid', $user->uuid)
        ->where('provider', 'github')
        ->first();

    expect($credential)->not->toBeNull()
        ->and($credential->credentials)->toBe(['token' => 'gho_elevated_token']);
});

test('connect callback updates existing credential', function () {
    $user = User::factory()->withGitHub()->create();

    UserGitCredential::factory()->github()->create([
        'user_uuid' => $user->uuid,
        'credentials' => ['token' => 'ghu_old', 'refresh_token' => 'ghr_old', 'expires_at' => now()->subHour()->getTimestamp()],
    ]);

    $socialiteUser = mockSocialiteUser(['id' => $user->github_id, 'token' => 'gho_elevated_token']);
    mockSocialiteCallback($socialiteUser);

    $response = $this->actingAs($user)
        ->withSession(['github_oauth_intent' => GitHubOAuthIntent::Connect])
        ->get(route('auth.github.callback'));

    $response->assertRedirect(route('settings.git-credentials'));
    $response->assertSessionHas('status', 'GitHub credentials updated successfully.');

    expect(UserGitCredential::where('user_uuid', $user->uuid)->sole()->credentials)->toBe(['token' => 'gho_elevated_token']);
});

test('connect callback keeps what renews an expiring GitHub token', function () {
    $this->freezeSecond();
    $user = User::factory()->withGitHub()->create();

    UserGitCredential::factory()->github()->create([
        'user_uuid' => $user->uuid,
        'credentials' => ['token' => 'ghu_old', 'refresh_token' => 'ghr_old', 'expires_at' => now()->subHour()->getTimestamp()],
    ]);

    mockSocialiteCallback(mockSocialiteUser([
        'id' => $user->github_id,
        'token' => 'ghu_token',
        'refresh_token' => 'ghr_refresh',
        'expires_in' => 28800,
    ]));

    $this->actingAs($user)
        ->withSession(['github_oauth_intent' => GitHubOAuthIntent::Connect])
        ->get(route('auth.github.callback'));

    expect(UserGitCredential::where('user_uuid', $user->uuid)->sole()->credentials)->toBe([
        'token' => 'ghu_token',
        'refresh_token' => 'ghr_refresh',
        'expires_at' => now()->addSeconds(28800)->getTimestamp(),
    ]);
});

test('connect callback names the credential after the GitHub account', function () {
    $user = User::factory()->withGitHub()->create();

    mockSocialiteCallback(mockSocialiteUser(['id' => $user->github_id, 'token' => 'gho_token', 'nickname' => 'octocat']));

    $this->actingAs($user)
        ->withSession(['github_oauth_intent' => GitHubOAuthIntent::Connect])
        ->get(route('auth.github.callback'));

    $credential = UserGitCredential::where('user_uuid', $user->uuid)->sole();

    expect($credential->name)->toBe('octocat')
        ->and($credential->account_id)->toBe((string) $user->github_id);
});

test('connect callback updates the credential of the same GitHub account after it was renamed', function () {
    $user = User::factory()->withGitHub()->create();

    UserGitCredential::factory()->github()->create(['user_uuid' => $user->uuid, 'name' => 'octocat', 'account_id' => '999']);
    $credential = UserGitCredential::factory()->github()->create([
        'user_uuid' => $user->uuid,
        'name' => 'Work',
        'account_id' => (string) $user->github_id,
    ]);

    mockSocialiteCallback(mockSocialiteUser(['id' => $user->github_id, 'token' => 'gho_refreshed', 'nickname' => 'octocat']));

    $this->actingAs($user)
        ->withSession(['github_oauth_intent' => GitHubOAuthIntent::Connect])
        ->get(route('auth.github.callback'))
        ->assertSessionHas('status', 'GitHub credentials updated successfully.');

    expect(UserGitCredential::where('user_uuid', $user->uuid)->count())->toBe(2)
        ->and($credential->fresh()->credentials['token'])->toBe('gho_refreshed')
        ->and($credential->fresh()->name)->toBe('Work');
});

test('connect callback adds a credential when connecting another GitHub account', function () {
    $user = User::factory()->withGitHub()->create();

    $existing = UserGitCredential::factory()->github()->create(['user_uuid' => $user->uuid, 'account_id' => '999']);
    $existingToken = $existing->credentials['token'];

    mockSocialiteCallback(mockSocialiteUser(['id' => $user->github_id, 'token' => 'gho_personal', 'nickname' => 'octocat']));

    $this->actingAs($user)
        ->withSession(['github_oauth_intent' => GitHubOAuthIntent::Connect])
        ->get(route('auth.github.callback'))
        ->assertSessionHas('status', 'GitHub credentials connected successfully.');

    expect(UserGitCredential::where('user_uuid', $user->uuid)->count())->toBe(2)
        ->and($existing->fresh()->credentials['token'])->toBe($existingToken);
});

test('connect callback leaves a named manual token alone', function () {
    $user = User::factory()->withGitHub()->create();

    $manual = UserGitCredential::factory()->github()->create(['user_uuid' => $user->uuid, 'name' => 'Deploy token']);
    $manualToken = $manual->credentials['token'];

    mockSocialiteCallback(mockSocialiteUser(['id' => $user->github_id, 'token' => 'gho_oauth', 'nickname' => 'octocat']));

    $this->actingAs($user)
        ->withSession(['github_oauth_intent' => GitHubOAuthIntent::Connect])
        ->get(route('auth.github.callback'))
        ->assertSessionHas('status', 'GitHub credentials connected successfully.');

    expect(UserGitCredential::where('user_uuid', $user->uuid)->count())->toBe(2)
        ->and($manual->fresh()->credentials['token'])->toBe($manualToken);
});

test('connect callback does not overwrite github_token on user', function () {
    $user = User::factory()->withGitHub()->create([
        'github_token' => 'gho_login_token',
    ]);

    $socialiteUser = mockSocialiteUser(['id' => $user->github_id, 'token' => 'gho_elevated_token']);
    mockSocialiteCallback($socialiteUser);

    $this->actingAs($user)
        ->withSession(['github_oauth_intent' => GitHubOAuthIntent::Connect])
        ->get(route('auth.github.callback'));

    $user->refresh();
    expect($user->github_token)->toBe('gho_login_token');
});

test('connect callback without auth redirects to login', function () {
    $socialiteUser = mockSocialiteUser();
    mockSocialiteCallback($socialiteUser);

    $response = $this->withSession(['github_oauth_intent' => GitHubOAuthIntent::Connect])
        ->get(route('auth.github.callback'));

    $response->assertRedirect(route('login'));
    $response->assertSessionHas('error');
});

test('callback without connect session performs normal login', function () {
    $user = User::factory()->withoutTwoFactor()->withGitHub()->create();

    $socialiteUser = mockSocialiteUser(['id' => $user->github_id]);
    mockSocialiteCallback($socialiteUser);

    $response = $this->get(route('auth.github.callback'));

    $response->assertRedirect(route('dashboard'));
    $this->assertAuthenticatedAs($user);
});

test('callback fires the login event', function () {
    Event::fake([Login::class]);

    $user = User::factory()->withoutTwoFactor()->withGitHub()->create(['github_id' => '12345678']);
    mockSocialiteCallback(mockSocialiteUser(['id' => '12345678']));

    $this->get(route('auth.github.callback'));

    Event::assertDispatched(Login::class, fn (Login $event) => $event->user->is($user));
});
