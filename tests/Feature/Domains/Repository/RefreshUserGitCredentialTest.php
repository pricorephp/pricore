<?php

use App\Domains\Repository\Actions\RefreshUserGitCredentialAction;
use App\Domains\Repository\Exceptions\GitProviderException;
use App\Domains\Repository\Services\GitProviders\GitProviderFactory;
use App\Models\Organization;
use App\Models\Repository;
use App\Models\User;
use App\Models\UserGitCredential;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;

beforeEach(function () {
    $this->freezeSecond();

    config()->set('services.github.client_id', 'github-client');
    config()->set('services.github.client_secret', 'github-secret');
    config()->set('services.gitlab.client_id', 'gitlab-client');
    config()->set('services.gitlab.client_secret', 'gitlab-secret');
    config()->set('services.gitlab.instance_uri', 'https://gitlab.com/');

    Http::preventStrayRequests();

    $this->renewals = new ArrayObject;
});

function answerRenewals(string $provider, ArrayObject $renewals, Response|Throwable|Closure ...$responses): void
{
    $stack = HandlerStack::create(new MockHandler(array_values($responses)));
    $stack->push(Middleware::history($renewals));

    Socialite::driver($provider)->setHttpClient(new Client(['handler' => $stack]));
}

function renewedToken(array $attributes = []): Response
{
    return new Response(200, [], (string) json_encode([
        'access_token' => 'new-token',
        'refresh_token' => 'new-refresh-token',
        'expires_in' => 28800,
        ...$attributes,
    ]));
}

function oauthCredential(string $provider, int $expiresIn, array $credentials = []): UserGitCredential
{
    return UserGitCredential::factory()->{$provider}()->create([
        'credentials' => [
            'token' => 'old-token',
            'refresh_token' => 'old-refresh-token',
            'expires_at' => now()->addSeconds($expiresIn)->getTimestamp(),
            ...$credentials,
        ],
    ]);
}

function repositoryUsing(UserGitCredential $credential): Repository
{
    return Repository::factory()->github()->create([
        'repo_identifier' => 'acme/billing',
        'credential_user_uuid' => $credential->user_uuid,
        'git_credential_uuid' => $credential->uuid,
    ]);
}

it('renews an expired GitHub token before calling GitHub', function () {
    answerRenewals('github', $this->renewals, renewedToken());
    Http::fake(['api.github.com/*' => Http::response(['full_name' => 'acme/billing'])]);

    $credential = oauthCredential('github', expiresIn: -60);

    GitProviderFactory::make(repositoryUsing($credential))->ensureRepositoryAccess();

    Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer new-token'));

    parse_str((string) $this->renewals[0]['request']->getBody(), $form);

    expect($form)->toMatchArray(['grant_type' => 'refresh_token', 'refresh_token' => 'old-refresh-token'])
        ->and($credential->refresh()->credentials)->toBe([
            'token' => 'new-token',
            'refresh_token' => 'new-refresh-token',
            'expires_at' => now()->addSeconds(28800)->getTimestamp(),
        ]);
});

it('renews an expired GitLab token and keeps its instance URL', function () {
    answerRenewals('gitlab', $this->renewals, renewedToken(['expires_in' => 7200]));

    $credential = oauthCredential('gitlab', expiresIn: -60, credentials: ['url' => 'https://gitlab.com']);

    app(RefreshUserGitCredentialAction::class)->handle($credential);

    expect((string) $this->renewals[0]['request']->getUri())->toBe('https://gitlab.com/oauth/token')
        ->and($credential->refresh()->credentials)->toEqual([
            'token' => 'new-token',
            'refresh_token' => 'new-refresh-token',
            'expires_at' => now()->addSeconds(7200)->getTimestamp(),
            'url' => 'https://gitlab.com',
        ]);
});

it('renews only a token that would expire during a sync', function (int $expiresIn, int $renewals) {
    answerRenewals('github', $this->renewals, renewedToken());

    app(RefreshUserGitCredentialAction::class)->handle(oauthCredential('github', $expiresIn));

    expect($this->renewals)->toHaveCount($renewals);
})->with([
    'expires within the longest sync' => [300, 1],
    'outlives the longest sync' => [301, 0],
]);

it('leaves a token without expiry as is', function () {
    answerRenewals('github', $this->renewals, renewedToken());

    $credential = UserGitCredential::factory()->github()->create(['credentials' => ['token' => 'ghp_typed']]);

    app(RefreshUserGitCredentialAction::class)->handle($credential);

    expect($this->renewals)->toHaveCount(0)
        ->and($credential->refresh()->credentials)->toBe(['token' => 'ghp_typed']);
});

it('waits for the renewal another sync holds and uses its token', function () {
    Sleep::fake(syncWithCarbon: true);
    answerRenewals('github', $this->renewals, renewedToken());

    $credential = oauthCredential('github', expiresIn: -60);
    $renewalKey = "git-credential-refresh:{$credential->uuid}";
    Cache::lock($renewalKey, 30)->get();

    Sleep::whenFakingSleep(function () use ($credential, $renewalKey) {
        UserGitCredential::query()->findOrFail($credential->uuid)->update(['credentials' => [
            'token' => 'token-of-the-other-sync',
            'refresh_token' => 'refresh-token-of-the-other-sync',
            'expires_at' => now()->addHours(8)->getTimestamp(),
        ]]);
        Cache::lock($renewalKey)->forceRelease();
    });

    app(RefreshUserGitCredentialAction::class)->handle($credential);

    expect($this->renewals)->toHaveCount(0)
        ->and($credential->credentials['token'])->toBe('token-of-the-other-sync');
});

it('keeps a credential replaced while the renewal was running', function (array $replacement) {
    $credential = oauthCredential('github', expiresIn: -60);

    answerRenewals('github', $this->renewals, function () use ($credential, $replacement) {
        UserGitCredential::query()->findOrFail($credential->uuid)->update(['credentials' => $replacement]);

        return renewedToken();
    });

    app(RefreshUserGitCredentialAction::class)->handle($credential);

    expect($this->renewals)->toHaveCount(1)
        ->and($credential->credentials)->toBe($replacement)
        ->and($credential->refresh()->credentials)->toBe($replacement);
})->with([
    'token typed by hand' => [['token' => 'ghp_typed']],
    'account reconnected' => [['token' => 'ghu_reconnected', 'refresh_token' => 'ghr_reconnected', 'expires_at' => 4102444800]],
]);

it('waits 30 seconds before retrying a refused renewal', function () {
    answerRenewals('github', $this->renewals, new Response(503), renewedToken());

    $credential = oauthCredential('github', expiresIn: -60);

    app(RefreshUserGitCredentialAction::class)->handle($credential);
    $this->travel(29)->seconds();
    app(RefreshUserGitCredentialAction::class)->handle($credential);

    expect($this->renewals)->toHaveCount(1);

    $this->travel(2)->seconds();
    app(RefreshUserGitCredentialAction::class)->handle($credential);

    expect($this->renewals)->toHaveCount(2)
        ->and($credential->credentials['token'])->toBe('new-token');
});

it('renews another credential right after a refused renewal', function () {
    answerRenewals('github', $this->renewals, new Response(503), renewedToken());

    $otherCredential = oauthCredential('github', expiresIn: -60);

    app(RefreshUserGitCredentialAction::class)->handle(oauthCredential('github', expiresIn: -60));
    app(RefreshUserGitCredentialAction::class)->handle($otherCredential);

    expect($otherCredential->refresh()->credentials['token'])->toBe('new-token');
});

it('keeps the stored token while another sync holds the renewal', function () {
    Sleep::fake(syncWithCarbon: true);
    answerRenewals('github', $this->renewals, renewedToken());

    $credential = oauthCredential('github', expiresIn: -60);
    Cache::lock("git-credential-refresh:{$credential->uuid}", 30)->get();

    app(RefreshUserGitCredentialAction::class)->handle($credential);

    expect($this->renewals)->toHaveCount(0)
        ->and($credential->refresh()->credentials['token'])->toBe('old-token');
});

it('reports the rejected token when the provider refuses the renewal', function (Response|Throwable $refusal, string $exception) {
    Log::spy();
    answerRenewals('github', $this->renewals, $refusal);
    Http::fake(['api.github.com/*' => Http::response(['message' => 'Bad credentials'], 401)]);

    $credential = oauthCredential('github', expiresIn: -60);
    $stored = $credential->credentials;

    expect(fn () => GitProviderFactory::make(repositoryUsing($credential))->ensureRepositoryAccess())
        ->toThrow(GitProviderException::class, 'GitHub rejected the token (HTTP 401)');

    expect($this->renewals)->toHaveCount(1)
        ->and($credential->refresh()->credentials)->toBe($stored);

    Log::shouldHaveReceived('warning')
        ->once()
        ->with('Git provider token could not be renewed', [
            'credential' => $credential->uuid,
            'provider' => 'github',
            'exception' => $exception,
        ]);
})->with([
    'error body with HTTP 200' => [fn () => new Response(200, [], '{"error":"bad_refresh_token"}'), TypeError::class],
    'HTTP 400' => [fn () => new Response(400, [], '{"error":"invalid_grant"}'), ClientException::class],
    'provider times out' => [fn () => new ConnectException('Timed out', new Request('POST', '/')), ConnectException::class],
]);

it('lists repositories and owners to import with a renewed token', function (string $route) {
    answerRenewals('github', $this->renewals, renewedToken());
    Http::fake(['api.github.com/*' => Http::response([])]);

    $credential = oauthCredential('github', expiresIn: -60);
    $user = User::query()->findOrFail($credential->user_uuid);
    $organization = Organization::factory()->create(['owner_uuid' => $user->uuid]);
    $organization->members()->attach($user->uuid, ['role' => 'owner', 'uuid' => (string) Str::uuid()]);

    $this->actingAs($user)
        ->getJson(route($route, ['organization' => $organization, 'provider' => 'github']))
        ->assertSuccessful();

    Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer new-token'));
    Http::assertNotSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer old-token'));
})->with(['organizations.repositories.suggest', 'organizations.repositories.owners']);
