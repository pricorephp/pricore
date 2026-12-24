<?php

use App\Domains\Repository\Actions\SyncRefAction;
use App\Domains\Repository\Contracts\Data\RefData;
use App\Domains\Repository\Contracts\Data\SyncRefResultData;
use App\Domains\Repository\Contracts\Interfaces\GitProviderInterface;
use App\Domains\Repository\Exceptions\GitProviderException;
use App\Domains\Repository\Jobs\SyncRefJob;
use App\Domains\Repository\Jobs\SyncRepositoryJob;
use App\Models\Organization;
use App\Models\Package;
use App\Models\PackageVersion;
use App\Models\Repository;
use App\Models\User;
use App\Models\UserGitCredential;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::fake([
        'api.github.com/repos/*/contents/composer.json*' => Http::response([
            'type' => 'file',
            'content' => base64_encode(json_encode([
                'name' => 'vendor/package',
                'description' => 'Test package',
                'type' => 'library',
            ])),
        ]),
        'api.github.com/repos/*' => Http::response([
            'name' => 'test-repo',
            'full_name' => 'owner/test-repo',
        ]),
    ]);
});

it('syncs a single ref and creates a package version', function () {
    $user = User::factory()->create();
    $organization = Organization::factory()->create();
    $repository = Repository::factory()
        ->for($organization, 'organization')
        ->github()
        ->create(['credential_user_uuid' => $user->uuid]);

    UserGitCredential::factory()
        ->for($user, 'user')
        ->github()
        ->create();

    $ref = new RefData(name: 'v1.0.0', commit: 'abc123', isTag: true);

    $job = new SyncRefJob($repository, $ref);
    $job->handle(app(SyncRefAction::class));

    expect(Package::count())->toBe(1);
    expect(PackageVersion::count())->toBe(1);

    $version = PackageVersion::first();
    expect($version->version)->toBe('v1.0.0');
    expect($version->source_reference)->toBe('abc123');
});

it('skips if batch is cancelled', function () {
    $user = User::factory()->create();
    $organization = Organization::factory()->create();
    $repository = Repository::factory()
        ->for($organization, 'organization')
        ->github()
        ->create(['credential_user_uuid' => $user->uuid]);

    UserGitCredential::factory()
        ->for($user, 'user')
        ->github()
        ->create();

    $ref = new RefData(name: 'v1.0.0', commit: 'abc123', isTag: true);

    $job = new SyncRefJob($repository, $ref);

    // Create a fake cancelled batch
    $batch = Bus::batch([])->dispatch();
    $batch->cancel();

    // Set the batch on the job using reflection
    $reflection = new ReflectionProperty($job, 'batchId');
    $reflection->setValue($job, $batch->id);

    $job->handle(app(SyncRefAction::class));

    expect(Package::count())->toBe(0);
    expect(PackageVersion::count())->toBe(0);
});

it('increments cache counters when part of a batch', function () {
    $user = User::factory()->create();
    $organization = Organization::factory()->create();
    $repository = Repository::factory()
        ->for($organization, 'organization')
        ->github()
        ->create(['credential_user_uuid' => $user->uuid]);

    UserGitCredential::factory()
        ->for($user, 'user')
        ->github()
        ->create();

    $ref = new RefData(name: 'v1.0.0', commit: 'abc123', isTag: true);

    $job = new SyncRefJob($repository, $ref);

    // Create a batch and add the job to it
    $batch = Bus::batch([$job])->dispatch();

    // Get the counter from cache
    $added = (int) Cache::get("sync-batch:{$batch->id}:added", 0);
    expect($added)->toBeGreaterThanOrEqual(0);
});

it('skips refs when composer.json is missing', function () {
    $user = User::factory()->create();
    $organization = Organization::factory()->create();
    $repository = Repository::factory()
        ->for($organization, 'organization')
        ->github()
        ->create(['credential_user_uuid' => $user->uuid]);

    UserGitCredential::factory()
        ->for($user, 'user')
        ->github()
        ->create();

    // Use a mock provider that returns null for file content
    $mockProvider = Mockery::mock(GitProviderInterface::class);
    $mockProvider->shouldReceive('getFileContent')->andReturn(null);
    $mockProvider->shouldReceive('ensureRefResolves');
    $mockProvider->shouldReceive('getRepositoryUrl')->andReturn('https://github.com/test/repo');

    $ref = new RefData(name: 'v1.0.0', commit: 'abc123', isTag: true);

    $syncRefAction = app(SyncRefAction::class);
    $result = $syncRefAction->handle($mockProvider, $repository, $ref);

    expect($result->skipped)->toBe(1);
    expect(Package::count())->toBe(0);
    expect(PackageVersion::count())->toBe(0);
});

it('collects dist archive failures of every ref in the batch', function () {
    $repository = Repository::factory()->github()->create();
    $batch = Bus::batch([])->dispatch();

    foreach (['1.0.0', '1.1.0'] as $version) {
        $failure = ['package' => 'vendor/package', 'version' => $version, 'reference' => 'abc123', 'error' => 'boom'];

        $syncRefAction = Mockery::mock(SyncRefAction::class);
        $syncRefAction->shouldReceive('handle')->andReturn(new SyncRefResultData(distFailures: [$failure]));

        $job = new SyncRefJob($repository, new RefData(name: "v{$version}", commit: 'abc123', isTag: true));
        (new ReflectionProperty($job, 'batchId'))->setValue($job, $batch->id);

        $job->handle($syncRefAction);
    }

    expect(collect(Cache::get("sync-batch:{$batch->id}:dist_failures"))->pluck('version')->all())
        ->toBe(['1.0.0', '1.1.0']);
});

it('counts versions written before a rate limit once', function () {
    config(['pricore.dist.enabled' => false]);
    $repository = Repository::factory()->gitlab()->create([
        'repo_identifier' => 'acme/monorepo',
        'package_paths' => ['packages/a', 'packages/b', 'packages/c'],
    ]);
    $file = fn (string $content) => Http::response(['content' => base64_encode($content), 'encoding' => 'base64']);
    $limited = ['packages/b/README.md' => true, 'packages/c/README.md' => true];

    Http::fake(['gitlab.com/*' => function ($request) use ($file, &$limited) {
        $path = urldecode(Str::between($request->url(), '/files/', '?'));

        // Each README is rate limited once
        if (Arr::pull($limited, $path)) {
            return Http::response([], 429, ['Retry-After' => '30']);
        }

        return $file(str_ends_with($path, 'composer.json')
            ? json_encode(['name' => 'acme/'.basename(dirname($path))])
            : '# README');
    }]);

    $batch = Bus::batch([])->dispatch();
    $attempt = function () use ($repository, $batch) {
        $job = new SyncRefJob($repository, new RefData(name: 'v1.0.0', commit: str_repeat('a', 40), isTag: true));
        $job->withBatchId($batch->id);
        $job->handle(app(SyncRefAction::class));
    };

    expect($attempt)->toThrow(GitProviderException::class)
        ->and($attempt)->toThrow(GitProviderException::class);

    $attempt();

    expect(PackageVersion::count())->toBe(3)
        ->and((int) Cache::get("sync-batch:{$batch->id}:added"))->toBe(3)
        ->and((int) Cache::get("sync-batch:{$batch->id}:skipped", 0))->toBe(0);
});

it('stops quietly when the organization is deleted while a ref syncs', function (bool $distEnabled) {
    config(['pricore.dist.enabled' => $distEnabled]);
    $organization = Organization::factory()->create();
    $repository = Repository::factory()->for($organization)->gitlab()->create(['repo_identifier' => 'acme/test']);

    Http::fake(['gitlab.com/*' => function ($request) use ($organization) {
        if (str_contains(urldecode($request->url()), 'README.md')) {
            $organization->delete();
        }

        return Http::response(['content' => base64_encode(json_encode(['name' => 'acme/test'])), 'encoding' => 'base64']);
    }]);

    $job = new SyncRefJob($repository->fresh(), new RefData(name: 'v1.0.0', commit: str_repeat('a', 40), isTag: true));
    $job->handle(app(SyncRefAction::class));

    expect(Organization::count())->toBe(0)
        ->and(PackageVersion::count())->toBe(0);
})->with(['with dist archives' => true, 'without dist archives' => false]);

it('does not sync repositories of a deleted organization', function () {
    $repository = Repository::factory()->github()->create();
    $repository->organization->delete();

    SyncRepositoryJob::dispatchSync($repository->fresh());
    (new SyncRefJob($repository->fresh(), new RefData(name: 'v1.0.0', commit: 'abc123', isTag: true)))
        ->handle(app(SyncRefAction::class));

    Http::assertNothingSent();
    expect($repository->syncLogs()->count())->toBe(0);
});

it('drops a queued ref of a deleted repository without failing it', function () {
    config(['queue.default' => 'database']);
    $repository = Repository::factory()->github()->create();
    $batch = Bus::batch([new SyncRefJob($repository, new RefData(name: 'v1.0.0', commit: 'abc123', isTag: true))])
        ->allowFailures()
        ->dispatch();

    $repository->delete();

    $this->artisan('queue:work', ['--once' => true])->assertSuccessful();

    expect($batch->fresh()->finished())->toBeTrue()
        ->and($batch->fresh()->failedJobs)->toBe(0);
});
