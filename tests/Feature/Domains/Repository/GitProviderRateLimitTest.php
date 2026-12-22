<?php

use App\Domains\Repository\Actions\RegisterWebhookAction;
use App\Domains\Repository\Actions\SyncRefAction;
use App\Domains\Repository\Contracts\Data\RefData;
use App\Domains\Repository\Contracts\Enums\WebhookRegistrationStatus;
use App\Domains\Repository\Exceptions\GitProviderException;
use App\Domains\Repository\Jobs\RegisterWebhookJob;
use App\Domains\Repository\Services\GitProviders\GitProviderFactory;
use App\Models\Organization;
use App\Models\Package;
use App\Models\PackageVersion;
use App\Models\Repository;
use App\Models\User;
use App\Models\UserGitCredential;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();

    $this->user = User::factory()->create();
    $this->organization = Organization::factory()->create(['owner_uuid' => $this->user->uuid]);
    $this->organization->members()->attach($this->user->uuid, ['role' => 'owner', 'uuid' => (string) Str::uuid()]);
    $this->credential = UserGitCredential::factory()->for($this->user, 'user')->gitlab()->create([
        'credentials' => ['token' => 'glpat-token'],
    ]);
    $this->createRepository = fn (string $identifier, array $attributes = []): Repository => Repository::factory()
        ->for($this->organization, 'organization')
        ->gitlab()
        ->create([
            'repo_identifier' => $identifier,
            'credential_user_uuid' => $this->user->uuid,
            'git_credential_uuid' => $this->credential->uuid,
            'webhook_id' => null,
            ...$attributes,
        ]);
    $this->rateLimit = fn () => Http::response(['message' => 'Too Many Requests'], 429, ['Retry-After' => '30']);
});

it('saves a version with its README once the rate limit has reset', function () {
    config(['pricore.dist.enabled' => false]);
    $repository = ($this->createRepository)('acme/app');
    $encoded = fn (string $content) => Http::response(['content' => base64_encode($content), 'encoding' => 'base64']);

    Http::fake([
        '*composer.json*' => $encoded('{"name":"acme/app"}'),
        '*README.md*' => Http::sequence()
            ->push(['message' => 'Too Many Requests'], 429, ['Retry-After' => '30'])
            ->pushResponse($encoded('# Hello')),
    ]);

    $sync = fn () => app(SyncRefAction::class)->handle(
        GitProviderFactory::make($repository),
        $repository,
        new RefData(name: 'v1.0.0', commit: str_repeat('a', 40), isTag: true),
    );

    expect($sync)->toThrow(GitProviderException::class)
        ->and(PackageVersion::query()->count())->toBe(0);

    $sync();

    expect(PackageVersion::query()->sole()->readme)->toBe('# Hello');
});

it('queues webhook registrations until the rate limit resets', function () {
    Http::fake(['*' => $this->rateLimit]);

    $registerWebhookAction = app(RegisterWebhookAction::class);

    expect($registerWebhookAction->handle(($this->createRepository)('acme/one')))->toBe(WebhookRegistrationStatus::Queued)
        ->and($registerWebhookAction->handle(($this->createRepository)('acme/two')))->toBe(WebhookRegistrationStatus::Queued);

    Http::assertSentCount(1);
    Queue::assertPushed(RegisterWebhookJob::class, 2);
    Queue::assertPushed(RegisterWebhookJob::class, fn (RegisterWebhookJob $job) => $job->delay > 0 && $job->delay <= 30);
});

it('registers a queued webhook', function () {
    Http::fake(['*/hooks' => Http::response(['id' => 42])]);
    $repository = ($this->createRepository)('acme/app');

    app()->call([new RegisterWebhookJob($repository), 'handle']);

    expect($repository->fresh()->webhook_id)->toBe('42')
        ->and($repository->fresh()->webhook_secret)->not->toBeNull();
});

it('releases a queued webhook while the provider is still limiting', function () {
    Http::fake(['*' => $this->rateLimit]);
    $registerWebhookJob = (new RegisterWebhookJob(($this->createRepository)('acme/app')))->withFakeQueueInteractions();

    $registerWebhookJob->middleware()[0]->handle($registerWebhookJob, fn ($job) => app()->call([$job, 'handle']));

    $registerWebhookJob->assertReleased(30);
});

it('does not create a second webhook when removing the old one is rate limited', function () {
    Http::fake(['*' => $this->rateLimit]);
    $repository = ($this->createRepository)('acme/app', ['webhook_id' => '7']);

    expect(app(RegisterWebhookAction::class)->handle($repository))->toBe(WebhookRegistrationStatus::Queued)
        ->and($repository->fresh()->webhook_id)->toBe('7');

    Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
});

it('tells that the webhook of a new repository is waiting for the rate limit', function () {
    Http::fake(['*' => $this->rateLimit]);

    $this->actingAs($this->user)
        ->post(route('organizations.repositories.store', $this->organization), [
            'provider' => 'gitlab',
            'repo_identifier' => 'acme/app',
        ])
        ->assertSessionHas('status', 'Repository added successfully. The webhook will be registered once the Git provider rate limit resets.');
});

it('does not count queued webhooks as failed in a bulk import', function () {
    Http::fake(['*' => $this->rateLimit]);

    $this->actingAs($this->user)
        ->post(route('organizations.repositories.bulk-store', $this->organization), [
            'provider' => 'gitlab',
            'repositories' => [['repo_identifier' => 'acme/one'], ['repo_identifier' => 'acme/two']],
        ])
        ->assertSessionHas('status', '2 repositories imported.');

    Http::assertSentCount(1);
    Queue::assertPushed(RegisterWebhookJob::class, 2);
});

it('answers with the retry delay when a list of the provider is rate limited', function (string $route) {
    Http::fake(['*' => $this->rateLimit]);

    $this->actingAs($this->user)
        ->getJson(route($route, ['organization' => $this->organization, 'provider' => 'gitlab', 'owner' => 'acme']))
        ->assertTooManyRequests()
        ->assertHeader('Retry-After', '30')
        ->assertJson(['error' => 'Git provider rate limit reached, retry in 30 seconds.']);
})->with(['organizations.repositories.owners', 'organizations.repositories.suggest']);

it('stops backfilling READMEs from a rate limited credential only', function () {
    Http::fake([
        '*limited*' => $this->rateLimit,
        '*open*' => Http::response(['content' => base64_encode('# Open'), 'encoding' => 'base64']),
    ]);

    $versions = collect([
        'acme/limited-one' => $this->credential->uuid,
        'acme/limited-two' => $this->credential->uuid,
        'acme/open' => null,
    ])->map(function (?string $credentialUuid, string $identifier) {
        $repository = ($this->createRepository)($identifier, ['git_credential_uuid' => $credentialUuid]);

        return PackageVersion::factory()
            ->forPackage(Package::factory()->forRepository($repository)->create(['name' => $identifier]))
            ->create(['readme' => null, 'source_tag' => 'v1.0.0']);
    });

    $this->artisan('pricore:backfill-readmes')
        ->expectsOutputToContain('2 version(s) left. Run the command again in 30 seconds.')
        ->assertFailed();

    expect($versions['acme/open']->fresh()->readme)->toBe('# Open')
        ->and($versions['acme/limited-one']->fresh()->readme)->toBeNull();

    Http::assertSentCount(2);
});
