<?php

use App\Domains\Auth\Contracts\Enums\GitLabOAuthIntent;
use App\Models\User;
use App\Models\UserGitCredential;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Event;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as TwoUser;
use SocialiteProviders\GitLab\Provider as GitLabSocialiteProvider;

uses()->group('auth', 'gitlab');

function mockGitLabSocialiteUser(array $attributes = []): SocialiteUser
{
    $defaults = [
        'id' => '87654321',
        'name' => 'Jane Doe',
        'email' => 'jane@example.com',
        'nickname' => 'janedoe',
        'avatar' => 'https://gitlab.com/uploads/-/system/user/avatar/87654321/avatar.png',
        'token' => 'glpat-test_token_abc123',
        'refresh_token' => null,
        'expires_in' => null,
        'confirmed_at' => '2024-01-01T00:00:00.000Z',
    ];

    $data = array_merge($defaults, $attributes);

    return (new TwoUser)
        ->setRaw(['confirmed_at' => $data['confirmed_at']])
        ->map([
            'id' => $data['id'],
            'name' => $data['name'],
            'email' => $data['email'],
            'nickname' => $data['nickname'],
            'avatar' => $data['avatar'],
        ])
        ->setToken($data['token'])
        ->setRefreshToken($data['refresh_token'])
        ->setExpiresIn($data['expires_in']);
}

function mockGitLabSocialiteCallback(SocialiteUser $user): void
{
    $provider = Mockery::mock(GitLabSocialiteProvider::class);
    $provider->shouldReceive('user')->andReturn($user);

    Socialite::shouldReceive('driver')->with('gitlab')->andReturn($provider);
}

function mockGitLabSocialiteRedirect(): void
{
    $provider = Mockery::mock(GitLabSocialiteProvider::class);
    $provider->shouldReceive('scopes')->andReturnSelf();
    $provider->shouldReceive('redirect')->andReturn(redirect('https://gitlab.com/oauth/authorize'));

    Socialite::shouldReceive('driver')->with('gitlab')->andReturn($provider);
}

test('redirect sends user to GitLab with read_user scope', function () {
    $provider = Mockery::mock(GitLabSocialiteProvider::class);
    $provider->shouldReceive('scopes')
        ->once()
        ->with(['read_user'])
        ->andReturnSelf();
    $provider->shouldReceive('redirect')
        ->once()
        ->andReturn(redirect('https://gitlab.com/oauth/authorize'));

    Socialite::shouldReceive('driver')->with('gitlab')->andReturn($provider);

    $response = $this->get(route('auth.gitlab.redirect'));

    $response->assertRedirect();
    $response->assertSessionHas('gitlab_oauth_intent', GitLabOAuthIntent::Login);
});

test('callback creates new user from GitLab', function () {
    config()->set('fortify.sign_up_enabled', true);

    $socialiteUser = mockGitLabSocialiteUser();
    mockGitLabSocialiteCallback($socialiteUser);

    $response = $this->withSession(['gitlab_oauth_intent' => GitLabOAuthIntent::Login])
        ->get(route('auth.gitlab.callback'));

    $response->assertRedirect(route('dashboard'));
    $response->assertSessionHas('analytics', [
        'event' => 'sign_up',
        'method' => 'gitlab',
    ]);
    $this->assertAuthenticated();

    $user = User::where('email', 'jane@example.com')->first();
    expect($user)->not->toBeNull()
        ->and($user->gitlab_id)->toBe('87654321')
        ->and($user->gitlab_nickname)->toBe('janedoe')
        ->and($user->avatar_url)->toBe('https://gitlab.com/uploads/-/system/user/avatar/87654321/avatar.png')
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->password)->toBeNull();
});

test('callback logs in existing user matched by gitlab_id', function () {
    $user = User::factory()->withoutTwoFactor()->withGitLab()->create([
        'gitlab_id' => '87654321',
    ]);

    $socialiteUser = mockGitLabSocialiteUser(['id' => '87654321', 'token' => 'glpat-new_token']);
    mockGitLabSocialiteCallback($socialiteUser);

    $response = $this->get(route('auth.gitlab.callback'));

    $response->assertRedirect(route('dashboard'));
    $this->assertAuthenticatedAs($user);

    $user->refresh();
    expect($user->gitlab_token)->toBe('glpat-new_token');
});

test('callback links GitLab account to existing user matched by email', function () {
    $user = User::factory()->withoutTwoFactor()->create(['email' => 'jane@example.com']);

    expect($user->gitlab_id)->toBeNull();

    $socialiteUser = mockGitLabSocialiteUser(['email' => 'jane@example.com']);
    mockGitLabSocialiteCallback($socialiteUser);

    $response = $this->get(route('auth.gitlab.callback'));

    $response->assertRedirect(route('dashboard'));
    $this->assertAuthenticatedAs($user);

    $user->refresh();
    expect($user->gitlab_id)->toBe('87654321')
        ->and($user->gitlab_nickname)->toBe('janedoe');
});

test('callback does not link GitLab account to existing user with an unverified email', function () {
    $user = User::factory()->withoutTwoFactor()->unverified()->create(['email' => 'jane@example.com']);

    $socialiteUser = mockGitLabSocialiteUser(['email' => 'jane@example.com']);
    mockGitLabSocialiteCallback($socialiteUser);

    $response = $this->get(route('auth.gitlab.callback'));

    $response->assertRedirect(route('login'));
    $response->assertSessionHas('error');
    $this->assertGuest();

    $user->refresh();
    expect($user->gitlab_id)->toBeNull()
        ->and($user->gitlab_token)->toBeNull()
        ->and(User::count())->toBe(1);
});

test('callback does not link GitLab account when GitLab has not confirmed the email', function () {
    $user = User::factory()->withoutTwoFactor()->create(['email' => 'jane@example.com']);

    $socialiteUser = mockGitLabSocialiteUser(['email' => 'jane@example.com', 'confirmed_at' => null]);
    mockGitLabSocialiteCallback($socialiteUser);

    $response = $this->get(route('auth.gitlab.callback'));

    $response->assertRedirect(route('login'));
    $response->assertSessionHas('error');
    $this->assertGuest();

    $user->refresh();
    expect($user->gitlab_id)->toBeNull()
        ->and($user->gitlab_token)->toBeNull()
        ->and(User::count())->toBe(1);
});

test('callback handles null email gracefully', function () {
    $socialiteUser = mockGitLabSocialiteUser(['email' => null]);
    mockGitLabSocialiteCallback($socialiteUser);

    $response = $this->get(route('auth.gitlab.callback'));

    $response->assertRedirect(route('login'));
    $response->assertSessionHas('error');
    $this->assertGuest();
});

test('callback handles GitLab authentication failure', function () {
    $provider = Mockery::mock(GitLabSocialiteProvider::class);
    $provider->shouldReceive('user')->andThrow(new Exception('OAuth failed'));

    Socialite::shouldReceive('driver')->with('gitlab')->andReturn($provider);

    $response = $this->get(route('auth.gitlab.callback'));

    $response->assertRedirect(route('login'));
    $response->assertSessionHas('error');
    $this->assertGuest();
});

test('callback handles GitLab authentication failure during connect', function () {
    $user = User::factory()->create();

    $provider = Mockery::mock(GitLabSocialiteProvider::class);
    $provider->shouldReceive('user')->andThrow(new Exception('OAuth failed'));

    Socialite::shouldReceive('driver')->with('gitlab')->andReturn($provider);

    $response = $this->actingAs($user)
        ->withSession(['gitlab_oauth_intent' => GitLabOAuthIntent::Connect])
        ->get(route('auth.gitlab.callback'));

    $response->assertRedirect(route('settings.git-credentials'));
    $response->assertSessionHas('error');
});

test('callback blocks new GitLab user when sign up is disabled', function () {
    config()->set('fortify.sign_up_enabled', false);

    $socialiteUser = mockGitLabSocialiteUser();
    mockGitLabSocialiteCallback($socialiteUser);

    $response = $this->withSession(['gitlab_oauth_intent' => GitLabOAuthIntent::Login])
        ->get(route('auth.gitlab.callback'));

    $response->assertRedirect(route('login'));
    $response->assertSessionHas('error', 'Registration is currently closed. You need an invitation to create an account.');
    $this->assertGuest();

    expect(User::where('email', 'jane@example.com')->exists())->toBeFalse();
});

test('callback allows new GitLab user with invitation token when sign up is disabled', function () {
    config()->set('fortify.sign_up_enabled', false);

    $socialiteUser = mockGitLabSocialiteUser();
    mockGitLabSocialiteCallback($socialiteUser);

    $response = $this->withSession([
        'gitlab_oauth_intent' => GitLabOAuthIntent::Login,
        'invitation_token' => 'test-token',
    ])->get(route('auth.gitlab.callback'));

    $response->assertRedirect(route('dashboard'));
    $this->assertAuthenticated();

    expect(User::where('email', 'jane@example.com')->exists())->toBeTrue();
});

test('connect route requires authentication', function () {
    $response = $this->get(route('settings.gitlab.connect'));

    $response->assertRedirect(route('login'));
});

test('connect route redirects to GitLab with api scope', function () {
    $user = User::factory()->create();

    $provider = Mockery::mock(GitLabSocialiteProvider::class);
    $provider->shouldReceive('scopes')
        ->once()
        ->with(['api'])
        ->andReturnSelf();
    $provider->shouldReceive('redirect')
        ->once()
        ->andReturn(redirect('https://gitlab.com/oauth/authorize'));

    Socialite::shouldReceive('driver')->with('gitlab')->andReturn($provider);

    $response = $this->actingAs($user)
        ->get(route('settings.gitlab.connect'));

    $response->assertRedirect();
    $response->assertSessionHas('gitlab_oauth_intent', GitLabOAuthIntent::Connect);
});

test('connect callback creates git credential for user', function () {
    $user = User::factory()->withGitLab()->create();

    $socialiteUser = mockGitLabSocialiteUser(['id' => $user->gitlab_id, 'token' => 'glpat-elevated_token']);
    mockGitLabSocialiteCallback($socialiteUser);

    $response = $this->actingAs($user)
        ->withSession(['gitlab_oauth_intent' => GitLabOAuthIntent::Connect])
        ->get(route('auth.gitlab.callback'));

    $response->assertRedirect(route('settings.git-credentials'));
    $response->assertSessionHas('status', 'GitLab credentials connected successfully.');

    $credential = UserGitCredential::where('user_uuid', $user->uuid)
        ->where('provider', 'gitlab')
        ->first();

    $expectedUrl = rtrim((string) config('services.gitlab.instance_uri'), '/');

    expect($credential)->not->toBeNull()
        ->and($credential->credentials['token'])->toBe('glpat-elevated_token')
        ->and($credential->credentials['url'])->toBe($expectedUrl);
});

test('connect callback keeps what renews an expiring GitLab token', function () {
    $this->freezeSecond();
    $user = User::factory()->withGitLab()->create();

    mockGitLabSocialiteCallback(mockGitLabSocialiteUser([
        'id' => $user->gitlab_id,
        'token' => 'gitlab-token',
        'refresh_token' => 'gitlab-refresh',
        'expires_in' => 7200,
    ]));

    $this->actingAs($user)
        ->withSession(['gitlab_oauth_intent' => GitLabOAuthIntent::Connect])
        ->get(route('auth.gitlab.callback'));

    expect(UserGitCredential::where('user_uuid', $user->uuid)->sole()->credentials)->toMatchArray([
        'token' => 'gitlab-token',
        'refresh_token' => 'gitlab-refresh',
        'expires_at' => now()->addSeconds(7200)->getTimestamp(),
    ]);
});

test('connect callback updates existing credential', function () {
    $user = User::factory()->withGitLab()->create();

    UserGitCredential::factory()->gitlab()->create([
        'user_uuid' => $user->uuid,
        'credentials' => ['token' => 'glpat-old', 'url' => config('services.gitlab.instance_uri')],
    ]);

    $socialiteUser = mockGitLabSocialiteUser(['id' => $user->gitlab_id, 'token' => 'glpat-elevated_token']);
    mockGitLabSocialiteCallback($socialiteUser);

    $response = $this->actingAs($user)
        ->withSession(['gitlab_oauth_intent' => GitLabOAuthIntent::Connect])
        ->get(route('auth.gitlab.callback'));

    $response->assertRedirect(route('settings.git-credentials'));
    $response->assertSessionHas('status', 'GitLab credentials updated successfully.');

    $credential = UserGitCredential::where('user_uuid', $user->uuid)->sole();
    $expectedUrl = rtrim((string) config('services.gitlab.instance_uri'), '/');

    expect($credential->credentials['token'])->toBe('glpat-elevated_token')
        ->and($credential->credentials['url'])->toBe($expectedUrl);
});

test('connect callback leaves credentials for other GitLab instances alone', function () {
    config()->set('services.gitlab.instance_uri', 'https://gitlab.com');

    $user = User::factory()->withGitLab()->create();

    $selfHosted = UserGitCredential::factory()->gitlab()->create([
        'user_uuid' => $user->uuid,
        'credentials' => ['token' => 'glpat-self-hosted', 'url' => 'https://gitlab.acme.test'],
    ]);

    mockGitLabSocialiteCallback(mockGitLabSocialiteUser(['id' => $user->gitlab_id, 'token' => 'glpat-elevated_token']));

    $this->actingAs($user)
        ->withSession(['gitlab_oauth_intent' => GitLabOAuthIntent::Connect])
        ->get(route('auth.gitlab.callback'))
        ->assertSessionHas('status', 'GitLab credentials connected successfully.');

    expect(UserGitCredential::where('user_uuid', $user->uuid)->count())->toBe(2)
        ->and($selfHosted->fresh()->credentials['token'])->toBe('glpat-self-hosted');
});

test('connect callback persists configured GitLab instance URI', function () {
    config()->set('services.gitlab.instance_uri', 'https://gitlab.example.com/');

    $user = User::factory()->withGitLab()->create();

    $socialiteUser = mockGitLabSocialiteUser(['id' => $user->gitlab_id, 'token' => 'glpat-elevated_token']);
    mockGitLabSocialiteCallback($socialiteUser);

    $this->actingAs($user)
        ->withSession(['gitlab_oauth_intent' => GitLabOAuthIntent::Connect])
        ->get(route('auth.gitlab.callback'));

    $credential = UserGitCredential::where('user_uuid', $user->uuid)
        ->where('provider', 'gitlab')
        ->sole();

    expect($credential->credentials['url'])->toBe('https://gitlab.example.com');
});

test('connect callback without auth redirects to login', function () {
    $socialiteUser = mockGitLabSocialiteUser();
    mockGitLabSocialiteCallback($socialiteUser);

    $response = $this->withSession(['gitlab_oauth_intent' => GitLabOAuthIntent::Connect])
        ->get(route('auth.gitlab.callback'));

    $response->assertRedirect(route('login'));
    $response->assertSessionHas('error');
});

test('callback fires the login event', function () {
    Event::fake([Login::class]);

    $user = User::factory()->withoutTwoFactor()->withGitLab()->create(['gitlab_id' => '87654321']);
    mockGitLabSocialiteCallback(mockGitLabSocialiteUser(['id' => '87654321']));

    $this->get(route('auth.gitlab.callback'));

    Event::assertDispatched(Login::class, fn (Login $event) => $event->user->is($user));
});
