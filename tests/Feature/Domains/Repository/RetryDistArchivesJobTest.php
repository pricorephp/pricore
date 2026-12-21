<?php

use App\Domains\Repository\Actions\CreateDistArchiveAction;
use App\Domains\Repository\Actions\SyncRefAction;
use App\Domains\Repository\Contracts\Data\DistArchiveData;
use App\Domains\Repository\Contracts\Data\RefData;
use App\Domains\Repository\Exceptions\GitProviderRateLimitedException;
use App\Domains\Repository\Jobs\RetryDistArchivesJob;
use App\Domains\Repository\Services\GitProviders\BitbucketProvider;
use App\Domains\Repository\Services\GitProviders\GitHubProvider;
use App\Domains\Repository\Services\GitProviders\GitLabProvider;
use App\Models\Package;
use App\Models\PackageVersion;
use App\Models\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    $this->commit = str_repeat('a', 40);
    $this->repository = Repository::factory()->github()->create([
        'repo_identifier' => 'acme/repo',
        'package_paths' => ['packages/a', 'packages/b'],
    ]);
    $this->retry = new RetryDistArchivesJob($this->repository->uuid, $this->commit);
    $this->failedVersion = function () {
        $package = Package::factory()->forOrganization($this->repository->organization)->forRepository($this->repository)->create();

        return PackageVersion::factory()->forPackage($package)->create([
            'source_reference' => $this->commit,
            'dist_path' => null,
            'dist_url' => null,
            'dist_failed_at' => now(),
        ]);
    };
});

it('passes the reset delay up from the archive endpoint', function (string $providerClass) {
    Http::fake(['*' => Http::response([], 429, ['Retry-After' => '90'])]);
    $provider = new $providerClass('acme/repo', []);
    $output = Storage::disk('local')->path('limited.zip');

    expect(fn () => $provider->downloadArchive($this->commit, $output, 'packages/a'))
        ->toThrow(fn (GitProviderRateLimitedException $e) => expect($e->retryAfter)->toBe(90));

    Http::assertSentCount(1);
})->with([GitHubProvider::class, GitLabProvider::class, BitbucketProvider::class]);

it('counts versions immediately and retries sibling archives together after the provider resets', function () {
    Queue::fake();
    $fixture = Storage::disk('local')->path('repo.zip');
    createTestZip($fixture, ['repo/packages/a/composer.json' => 'a', 'repo/packages/b/composer.json' => 'b']);
    Http::fake([
        '*/zipball/*' => Http::sequence()->push([], 429, ['Retry-After' => '90'])->push(file_get_contents($fixture)),
        '*/contents/*' => fn ($request) => Http::response([
            'type' => 'file',
            'content' => base64_encode(json_encode(['name' => str_contains($request->url(), '/packages/a/') ? 'acme/a' : 'acme/b'])),
        ]),
    ]);

    $result = app(SyncRefAction::class)->handle(new GitHubProvider('acme/repo', []), $this->repository, new RefData('main', $this->commit));

    expect($result->added)->toBe(2)
        ->and($result->skipped)->toBe(0)
        ->and(PackageVersion::whereNotNull('dist_failed_at')->count())->toBe(2)
        ->and(Http::recorded(fn ($request) => str_contains($request->url(), '/zipball/')))->toHaveCount(1);

    Queue::assertPushed(RetryDistArchivesJob::class, 1);
    Queue::assertPushed(RetryDistArchivesJob::class, fn ($job) => $job->uniqueId() === $this->retry->uniqueId() && $job->delay === 90);
    $this->travel(91)->seconds();
    app()->call([$this->retry, 'handle']);
    expect(PackageVersion::whereNotNull('dist_failed_at')->count())->toBe(0)
        ->and(PackageVersion::count())->toBe(2)
        ->and(Http::recorded(fn ($request) => str_contains($request->url(), '/zipball/')))->toHaveCount(2);

    foreach (PackageVersion::all() as $version) {
        Storage::disk('local')->assertExists($version->dist_path);
    }
});

it('releases the retry when the provider is still limiting downloads', function () {
    ($this->failedVersion)();
    Http::fake(['*' => Http::response([], 429, ['Retry-After' => '45'])]);
    $this->retry->withFakeQueueInteractions();
    $this->retry->middleware()[0]->handle($this->retry, fn ($job) => app()->call([$job, 'handle']));

    $this->retry->assertReleased(45);
    expect(Cache::has("git-provider-rate-limit:{$this->repository->uuid}"))->toBeTrue();
});

it('skips obsolete retries', function (string $reason) {
    $version = ($this->failedVersion)();
    match ($reason) {
        'advanced' => $version->update(['source_reference' => str_repeat('b', 40)]),
        'recovered' => $version->update(['dist_failed_at' => null]),
        'detached' => $version->package->update(['repository_uuid' => null]),
        'deleted' => $version->delete(),
        'disabled' => config(['pricore.dist.enabled' => false]),
    };
    Http::fake();

    app()->call([$this->retry, 'handle']);

    Http::assertNothingSent();
})->with(['advanced', 'recovered', 'detached', 'deleted', 'disabled']);

it('does not publish an old archive if a branch moves while the download runs', function () {
    $version = ($this->failedVersion)();
    $this->mock(CreateDistArchiveAction::class)->shouldReceive('handle')->once()->andReturnUsing(function () use ($version) {
        $version->update(['source_reference' => str_repeat('b', 40)]);

        return new DistArchiveData('stale.zip', 'sha', 3);
    });

    app()->call([$this->retry, 'handle']);

    expect($version->refresh()->dist_path)->toBeNull()
        ->and($version->dist_failed_at)->not->toBeNull()
        ->and($version->archives()->exists())->toBeFalse();
});
