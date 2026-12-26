<?php

use App\Domains\Repository\Actions\RemoveDistArchiveTask;
use App\Domains\Repository\Actions\SyncRefAction;
use App\Domains\Repository\Contracts\Data\RefData;
use App\Domains\Repository\Contracts\Data\SyncRefResultData;
use App\Domains\Repository\Contracts\Interfaces\GitProviderInterface;
use App\Domains\Repository\Exceptions\GitProviderRateLimitedException;
use App\Models\Organization;
use App\Models\Package;
use App\Models\PackageVersion;
use App\Models\Repository;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToWriteFile;

beforeEach(function () {
    Storage::fake('local');

    $this->organization = Organization::factory()->create(['slug' => 'acme']);
    $this->repository = Repository::factory()
        ->github()
        ->forOrganization($this->organization)
        ->create();

    $this->syncBranch = function (string $commit, bool $archiveSucceeds = true, ?Closure $whileDownloading = null): SyncRefResultData {
        $provider = Mockery::mock(GitProviderInterface::class);
        $provider->shouldReceive('listDirectory')->andReturn([]);

        $provider->shouldReceive('getFileContent')
            ->andReturnUsing(fn (string $ref, string $path) => $path === 'composer.json'
                ? json_encode(['name' => 'acme/test-package', 'type' => 'library'])
                : null);
        $provider->shouldReceive('getRepositoryUrl')
            ->andReturn('https://github.com/acme/test-package.git');
        $provider->shouldReceive('getRepositoryIdentifier')
            ->andReturn('acme/test-package');
        $provider->shouldReceive('downloadArchive')
            ->andReturnUsing(function (string $ref, string $outputPath) use ($commit, $archiveSucceeds, $whileDownloading) {
                $whileDownloading?->__invoke();

                if (! $archiveSucceeds) {
                    return false;
                }

                file_put_contents($outputPath, "zip-for-{$commit}");

                return true;
            });

        return app(SyncRefAction::class)->handle(
            $provider,
            $this->repository,
            new RefData(name: 'main', commit: $commit),
        );
    };
});

it('keeps the branch on its previous commit until the new archive builds', function () {
    $firstCommit = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    $secondCommit = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    ($this->syncBranch)($firstCommit);

    $result = ($this->syncBranch)($secondCommit, archiveSucceeds: false);

    $packageVersion = PackageVersion::query()->sole();

    expect($packageVersion->source_reference)->toBe($firstCommit)
        ->and($packageVersion->dist_shasum)->toBe(sha1("zip-for-{$firstCommit}"))
        ->and($packageVersion->dist_failed_at)->toBeNull()
        ->and($this->repository->fresh()->sync_requested_at)->toBeNull()
        ->and($result->updated)->toBe(0)
        ->and($result->distFailures)->toHaveCount(1)
        ->and($result->distFailures[0])->toMatchArray([
            'package' => 'acme/test-package',
            'version' => 'dev-main',
            'reference' => $secondCommit,
        ]);

    ($this->syncBranch)($secondCommit);

    $packageVersion->refresh();

    expect($packageVersion->source_reference)->toBe($secondCommit)
        ->and($packageVersion->dist_shasum)->toBe(sha1("zip-for-{$secondCommit}"));
});

it('hides a new version from the metadata until its archive builds', function () {
    $commit = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    $result = ($this->syncBranch)($commit, archiveSucceeds: false);

    $packageVersion = PackageVersion::query()->sole();

    expect($packageVersion->dist_failed_at)->not->toBeNull()
        ->and($packageVersion->dist_url)->toBeNull()
        ->and($result->added)->toBe(1)
        ->and($result->distFailures)->toHaveCount(1);

    expect(($this->syncBranch)($commit)->skipped)->toBe(1);

    $packageVersion->refresh();

    expect($packageVersion->dist_failed_at)->toBeNull()
        ->and($packageVersion->dist_shasum)->toBe(sha1("zip-for-{$commit}"));
});

it('moves a version not published yet to the new commit', function () {
    $firstCommit = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    $secondCommit = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    ($this->syncBranch)($firstCommit, archiveSucceeds: false);
    ($this->syncBranch)($secondCommit, archiveSucceeds: false);

    $packageVersion = PackageVersion::query()->sole();

    expect($packageVersion->source_reference)->toBe($secondCommit)
        ->and($packageVersion->dist_failed_at)->not->toBeNull();
});

it('requests another sync for a branch kept on its commit by a rate limit', function () {
    Queue::fake();
    $firstCommit = str_repeat('a', 40);

    ($this->syncBranch)($firstCommit);
    ($this->syncBranch)(str_repeat('b', 40), whileDownloading: fn () => throw new GitProviderRateLimitedException(60));

    expect(PackageVersion::query()->sole()->source_reference)->toBe($firstCommit)
        ->and($this->repository->fresh()->sync_requested_at)->not->toBeNull();
});

it('reuses the archive of a branch for a tag at the same commit', function () {
    $commit = str_repeat('a', 40);
    $provider = Mockery::mock(GitProviderInterface::class);
    $provider->shouldReceive('listDirectory')->andReturn([]);
    $provider->shouldReceive('getFileContent')->andReturnUsing(fn (string $ref, string $path) => $path === 'composer.json'
        ? json_encode(['name' => 'acme/test-package', 'type' => 'library'])
        : null);
    $provider->shouldReceive('getRepositoryUrl')->andReturn('https://github.com/acme/test-package.git');
    $provider->shouldReceive('getRepositoryIdentifier')->andReturn('acme/test-package');
    $provider->shouldReceive('downloadArchive')->once()->andReturnUsing(fn (string $ref, string $outputPath) => file_put_contents($outputPath, 'tree') !== false);

    app(SyncRefAction::class)->handle($provider, $this->repository, new RefData(name: 'main', commit: $commit));
    app(SyncRefAction::class)->handle($provider, $this->repository, new RefData(name: '1.0.0', commit: $commit, isTag: true));

    $tag = PackageVersion::query()->where('version', '1.0.0')->sole();

    expect($tag->dist_shasum)->toBe(sha1('tree'))
        ->and($tag->dist_failed_at)->toBeNull();
});

it('locks versions by primary key only, so parallel syncs do not deadlock on MySQL', function () {
    $outsideLevel = DB::transactionLevel();
    $lookups = [];
    DB::listen(function (QueryExecuted $query) use ($outsideLevel, &$lookups) {
        if (DB::transactionLevel() > $outsideLevel && preg_match('/^select .* from .package_versions. where (.*)/', $query->sql, $matches)) {
            $lookups[] = $matches[1];
        }
    });

    ($this->syncBranch)(str_repeat('a', 40));
    expect($lookups)->toBeEmpty();

    ($this->syncBranch)(str_repeat('b', 40));
    expect($lookups)->toHaveCount(1)
        ->and($lookups[0])->toContain('uuid')->not->toContain('package_uuid');
});

it('publishes versions without an archive when dist archives are disabled', function () {
    config(['pricore.dist.enabled' => false]);

    expect(($this->syncBranch)('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', archiveSucceeds: false)->added)->toBe(1)
        ->and(PackageVersion::query()->sole()->dist_url)->toBeNull();
});

it('rebuilds the archive of a version published before archives gated publishing', function () {
    $commit = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    // Syncs published versions first and marked their archive failed afterwards
    config(['pricore.dist.enabled' => false]);
    ($this->syncBranch)($commit);
    config(['pricore.dist.enabled' => true]);
    PackageVersion::query()->sole()->update(['dist_failed_at' => now()]);

    expect(($this->syncBranch)($commit)->skipped)->toBe(1);

    $packageVersion = PackageVersion::query()->sole();

    expect($packageVersion->source_reference)->toBe($commit)
        ->and($packageVersion->dist_url)->not->toBeNull()
        ->and($packageVersion->dist_shasum)->toBe(sha1("zip-for-{$commit}"))
        ->and($packageVersion->dist_failed_at)->toBeNull();
});

it('keeps retrying an archive that fails again', function () {
    $commit = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    ($this->syncBranch)($commit, archiveSucceeds: false);

    $result = ($this->syncBranch)($commit, archiveSucceeds: false);

    $packageVersion = PackageVersion::query()->sole();

    expect($packageVersion->dist_url)->toBeNull()
        ->and($packageVersion->dist_failed_at)->not->toBeNull()
        ->and($result->distFailures)->toHaveCount(1);
});

it('leaves a version another sync published while a retry was downloading', function (bool $retrySucceeds) {
    $retriedCommit = str_repeat('a', 40);
    $publishedCommit = str_repeat('b', 40);

    ($this->syncBranch)($retriedCommit, archiveSucceeds: false);
    $this->travel(1)->minutes();
    ($this->syncBranch)($retriedCommit, archiveSucceeds: $retrySucceeds, whileDownloading: fn () => ($this->syncBranch)($publishedCommit));

    $packageVersion = PackageVersion::query()->sole();

    expect($packageVersion->source_reference)->toBe($publishedCommit)
        ->and($packageVersion->dist_shasum)->toBe(sha1("zip-for-{$publishedCommit}"))
        ->and($packageVersion->dist_failed_at)->toBeNull()
        ->and($packageVersion->archives()->whereNull('detached_at')->sole()->source_reference)->toBe($publishedCommit);
})->with([
    'retry succeeds' => [true],
    'retry fails' => [false],
]);

it('does not rebuild a dist archive that was removed on purpose', function () {
    $commit = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    ($this->syncBranch)($commit);

    // Release retention removes archives through this task.
    app(RemoveDistArchiveTask::class)->handle(PackageVersion::query()->sole());

    expect(($this->syncBranch)($commit)->skipped)->toBe(1);

    $packageVersion = PackageVersion::query()->sole();

    // Left for the first download to rebuild, not the sync
    expect($packageVersion->archives()->sole()->file_removed_at)->not->toBeNull()
        ->and($packageVersion->dist_failed_at)->toBeNull();
});

it('skips an unchanged commit that already has a dist archive', function () {
    $commit = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    ($this->syncBranch)($commit);

    expect(($this->syncBranch)($commit, archiveSucceeds: false)->skipped)->toBe(1)
        ->and(PackageVersion::query()->sole()->dist_shasum)->toBe(sha1("zip-for-{$commit}"));
});

it('retries a rejected write without publishing a missing archive', function () {
    $commit = str_repeat('a', 40);
    $disk = Storage::disk('local');
    $failed = Mockery::mock(Filesystem::class);
    $failed->shouldReceive('put')->once()->andReturnFalse();
    Storage::set('local', $failed);

    ($this->syncBranch)($commit);
    $version = PackageVersion::query()->sole();
    expect($version->dist_path)->toBeNull()
        ->and($version->dist_failed_at)->not->toBeNull()
        ->and($version->archives()->exists())->toBeFalse();

    Storage::set('local', $disk);
    ($this->syncBranch)($commit);
    $disk->assertExists($version->refresh()->dist_path);
});

it('keeps a version hidden when its archive cannot be stored', function (Closure $put) {
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('put')->andReturnUsing($put);
    Storage::set('local', $disk);

    $result = ($this->syncBranch)('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');

    expect(PackageVersion::query()->sole()->dist_failed_at)->not->toBeNull()
        ->and($result->added)->toBe(1)
        ->and($result->distFailures)->toHaveCount(1);
})->with([
    'disk without throw' => [fn () => false],
    'disk with throw' => [fn () => throw UnableToWriteFile::atLocation('archive.zip')],
]);

it('leaves a version alone that another ref published while its archive failed', function () {
    $otherCommit = 'cccccccccccccccccccccccccccccccccccccccc';

    ($this->syncBranch)('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', archiveSucceeds: false, whileDownloading: fn () => PackageVersion::factory()->create([
        'package_uuid' => Package::query()->sole()->uuid,
        'version' => 'dev-main',
        'source_reference' => $otherCommit,
    ]));

    $packageVersion = PackageVersion::query()->sole();

    expect($packageVersion->source_reference)->toBe($otherCommit)
        ->and($packageVersion->dist_url)->not->toBeNull()
        ->and($packageVersion->dist_failed_at)->toBeNull();
});
