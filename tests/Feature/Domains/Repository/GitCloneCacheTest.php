<?php

use App\Domains\Repository\Actions\CleanupGitCloneAction;
use App\Domains\Repository\Actions\CreateGitCloneAction;
use App\Domains\Repository\Exceptions\GitProviderException;
use App\Domains\Repository\Exceptions\UnsafeGitRemoteException;
use App\Domains\Repository\Services\GitCloneCache;
use App\Domains\Repository\Services\GitRemotes\GitRemotePolicy;
use App\Models\Repository;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Yaml\Yaml;

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/pricore-idle-'.bin2hex(random_bytes(6));
    $this->app->useStoragePath($this->root);
    $this->idle = storage_path('app/git-clones/idle');
    $this->repository = Repository::factory()->create([
        'provider' => 'git',
        'repo_identifier' => 'https://git.example.test/acme/package.git',
    ]);
    $this->cache = app(GitCloneCache::class);
    $this->cleanup = app(CleanupGitCloneAction::class);
    $this->clone = app(CreateGitCloneAction::class);
    $this->createFixture = function (Repository $repository, int $bytes = 10): string {
        $path = $this->cache->checkout($repository, app(GitRemotePolicy::class)->resolve($repository->repo_identifier));
        File::ensureDirectoryExists($path.'/objects');
        file_put_contents($path.'/objects/test', str_repeat('a', $bytes));

        return $path;
    };

    config(['pricore.git.clone_cache_minutes' => 60, 'pricore.git.clone_cache_max_mb' => 1]);
});

afterEach(function () {
    File::deleteDirectory($this->root);
});

it('keeps checked-out clones separate and fetches fresh refs before reuse', function () {
    $path = ($this->createFixture)($this->repository);
    $this->cleanup->handle($path);

    Process::fake();
    $checkout = $this->clone->handle($this->repository);
    $other = $this->clone->handle($this->repository);
    expect(is_dir($path))->toBeFalse()
        ->and(is_file($checkout.'/objects/test'))->toBeTrue()
        ->and($other)->not->toBe($checkout)
        ->and(File::directories($this->idle))->toBe([]);
    Process::assertRan(fn (PendingProcess $process) => $process->path === $checkout
        && array_slice($process->command, -6) === ['fetch', '--prune', '--', $this->repository->repo_identifier, '+refs/heads/*:refs/heads/*', '+refs/tags/*:refs/tags/*']);
    Process::assertRan(fn (PendingProcess $process) => in_array('clone', $process->command, true));

    $this->travel(61)->minutes();
    $this->cache->prune();
    expect(is_dir($checkout))->toBeTrue();
});

it('rechecks the remote before reusing a clone', function () {
    $this->cleanup->handle(($this->createFixture)($this->repository));
    $this->hostResolver->set('git.example.test', ['127.0.0.1']);
    Process::fake();
    expect(fn () => $this->clone->handle($this->repository))->toThrow(UnsafeGitRemoteException::class);
    Process::assertNothingRan();
});

it('isolates cached clones by repository and upstream', function () {
    $this->cleanup->handle(($this->createFixture)($this->repository));
    $other = Repository::factory()->create(['provider' => 'git', 'repo_identifier' => $this->repository->repo_identifier]);
    $this->repository->repo_identifier = 'https://git.example.test/different.git';

    Process::fake();
    $this->clone->handle($other);
    $this->clone->handle($this->repository);
    Process::assertRanTimes(fn (PendingProcess $process) => in_array('clone', $process->command, true), 2);
    expect(File::directories($this->idle))->toHaveCount(1);
});

it('discards a failed fetch and starts fresh next time', function () {
    $this->cleanup->handle(($this->createFixture)($this->repository));
    Process::fake(['*' => Process::sequence()
        ->push(Process::result(errorOutput: 'fetch failed', exitCode: 1))
        ->push(Process::result())]);

    expect(fn () => $this->clone->handle($this->repository))->toThrow(GitProviderException::class, 'fetch failed')
        ->and(File::directories(storage_path('app/git-clones')))->toBe([$this->idle]);

    $this->clone->handle($this->repository);
    Process::assertRan(fn (PendingProcess $process) => in_array('clone', $process->command, true));
});

it('skips credentials and sensitive URLs when storing a clone', function (string $url) {
    $this->repository->repo_identifier = $url;
    $path = ($this->createFixture)($this->repository);
    $this->cleanup->handle($path);
    expect(is_dir($path))->toBeFalse()->and(is_dir($this->idle))->toBeFalse();
})->with([
    'https://alice:secret@git.example.test/acme/package.git',
    'https://secret@git.example.test/acme/package.git',
    'https://git.example.test/acme/package.git?token=secret',
]);

it('removes expired clones and skips them before scheduled cleanup', function () {
    $this->cleanup->handle(($this->createFixture)($this->repository));
    $this->travel(60)->minutes();
    Process::fake();
    $this->clone->handle($this->repository);
    Process::assertRan(fn (PendingProcess $process) => in_array('clone', $process->command, true));
    $this->cache->prune();
    expect(File::directories($this->idle))->toBe([]);
});

it('evicts old entries to fit the shared byte budget and skips oversized clones', function () {
    $other = Repository::factory()->create(['provider' => 'git', 'repo_identifier' => 'git@git.example.test:acme/other.git']);
    $this->cleanup->handle(($this->createFixture)($this->repository, 650000));
    $previous = File::directories($this->idle);
    $this->travel(1)->seconds();
    $this->cleanup->handle(($this->createFixture)($other, 650000));
    $this->cleanup->handle(($this->createFixture)($this->repository, 1100000));

    expect($previous)->toHaveCount(1)
        ->and(File::directories($this->idle))->toHaveCount(1)->not->toBe($previous);
});

it('removes idle clones when caching is disabled and leaves no new entries', function () {
    $this->cleanup->handle(($this->createFixture)($this->repository));
    config(['pricore.git.clone_cache_minutes' => 0]);
    $this->cache->prune();
    $path = ($this->createFixture)($this->repository);
    $this->cleanup->handle($path);

    expect(File::directories($this->idle))->toBe([])->and(is_dir($path))->toBeFalse();
});

it('falls back to normal cleanup when the cache is locked', function () {
    $path = ($this->createFixture)($this->repository);
    Cache::lock('git-clone-cache', 60)->get(fn () => $this->cleanup->handle($path));
    expect(is_dir($path))->toBeFalse()->and(is_dir($this->idle))->toBeFalse();
});

it('cleans abandoned checkouts after a day', function () {
    $path = ($this->createFixture)($this->repository);
    $this->travel(25)->hours();
    $this->cache->prune();

    expect(is_dir($path))->toBeFalse();
});

it('passes the same retention and budget to every clone consumer', function (string $file) {
    $compose = Yaml::parseFile(base_path($file));
    foreach (['app', 'horizon', 'scheduler'] as $service) {
        expect($compose['services'][$service]['environment'])->toContain(
            'GIT_CLONE_CACHE_MINUTES=${GIT_CLONE_CACHE_MINUTES:-0}',
            'GIT_CLONE_CACHE_MAX_MB=${GIT_CLONE_CACHE_MAX_MB:-1024}',
        );
    }
})->with(['docker-compose.yml', 'docker-compose.dev.yml']);
