<?php

use App\Domains\Repository\Actions\SyncRefAction;
use App\Domains\Repository\Contracts\Data\RefData;
use App\Domains\Repository\Contracts\Enums\GitProvider;
use App\Domains\Repository\Contracts\Interfaces\GitProviderInterface;
use App\Domains\Repository\Exceptions\GitProviderException;
use App\Domains\Repository\Services\RepositoryFileCache;
use App\Models\PackageVersion;
use App\Models\Repository;

beforeEach(function () {
    config(['pricore.dist.enabled' => false]);
    $this->commit = str_repeat('a', 40);
});

it('reads paths, manifests and alternate README names at the discovered commit and reuses the bytes for a tag', function (string $host) {
    $repository = Repository::factory()->withPackagePaths(['packages/*'])->create(['provider' => $host]);
    $provider = Mockery::mock(GitProviderInterface::class);
    $provider->shouldReceive('getRepositoryUrl')->andReturn('https://example.test/acme/app.git');
    $provider->shouldReceive('listDirectory')->twice()->with($this->commit, 'packages')
        ->andReturn([['name' => 'app', 'type' => 'dir']]);
    $provider->shouldReceive('getFileContent')->once()->with($this->commit, 'packages/app/composer.json')
        ->andReturn('{"name":"acme/app"}');
    $provider->shouldReceive('getFileContent')->once()->with($this->commit, 'packages/app/README.md')->andReturnNull();
    $provider->shouldReceive('listDirectory')->once()->with($this->commit, 'packages/app')
        ->andReturn([['name' => 'readme.markdown', 'type' => 'file']]);
    $provider->shouldReceive('getFileContent')->once()->with($this->commit, 'packages/app/readme.markdown')
        ->andReturn('Read me');

    app(SyncRefAction::class)->handle($provider, $repository, new RefData('main', $this->commit));
    app(SyncRefAction::class)->handle($provider, $repository->fresh(), new RefData('v1.0.0', $this->commit, isTag: true));

    $versions = PackageVersion::query()->orderBy('version')->get();
    expect($versions->pluck('version')->all())->toBe(['dev-main', 'v1.0.0'])
        ->and($versions->pluck('source_tag')->all())->toBe(['main', 'v1.0.0'])
        ->and($versions->pluck('source_reference')->all())->toBe([$this->commit, $this->commit])
        ->and($versions->pluck('readme')->all())->toBe(['Read me', 'Read me']);
})->with(['github', 'gitlab', 'bitbucket']);

it('reuses malformed bytes without marking a ref empty or deleting its last readable version', function () {
    $repository = Repository::factory()->github()->create();
    $provider = Mockery::mock(GitProviderInterface::class);
    $provider->shouldReceive('getRepositoryUrl')->andReturn('https://example.test/acme/app.git');
    $provider->shouldReceive('getFileContent')->once()->with($this->commit, 'composer.json')->andReturn('{"name":"acme/app"}');
    $provider->shouldReceive('getFileContent')->once()->with($this->commit, 'README.md')->andReturn('Original');
    $broken = str_repeat('b', 40);
    $provider->shouldReceive('getFileContent')->once()->with($broken, 'composer.json')->andReturn('{broken');

    $action = app(SyncRefAction::class);
    $action->handle($provider, $repository, new RefData('main', $this->commit));
    for ($attempt = 0; $attempt < 2; $attempt++) {
        $result = $action->handle($provider, $repository, new RefData('main', $broken));
        expect($result->skipped)->toBe(1)
            ->and($result->empty)->toBeFalse()
            ->and($repository->emptyRefs()->exists())->toBeFalse()
            ->and(PackageVersion::query()->sole()->source_reference)->toBe($this->commit);
    }
});

it('scopes file contents to one repository, commit and path, and expires them', function () {
    $first = Repository::factory()->github()->create();
    $second = Repository::factory()->github()->create();
    $cache = app(RepositoryFileCache::class);

    expect($cache->remember($first, $this->commit, 'composer.json', fn () => 'first'))->toBe('first')
        ->and($cache->remember($second, $this->commit, 'composer.json', fn () => 'second'))->toBe('second')
        ->and($cache->remember($first, $this->commit, 'pkg/composer.json', fn () => 'nested'))->toBe('nested')
        ->and($cache->remember($first, str_repeat('b', 40), 'composer.json', fn () => 'other'))->toBe('other');

    $this->travel(16)->minutes();
    expect($cache->remember($first, $this->commit, 'composer.json', fn () => 'again'))->toBe('again');
});

it('does not cache failed reads, missing files, large files or local Git reads', function () {
    $repository = Repository::factory()->github()->create();
    $cache = app(RepositoryFileCache::class);
    $read = fn ($value) => $cache->remember($repository, $this->commit, 'file', fn () => $value);

    expect(fn () => $cache->remember($repository, $this->commit, 'file', fn () => throw new GitProviderException('Failed')))
        ->toThrow(GitProviderException::class);
    $large = str_repeat('x', 16 * 1024 + 1);
    expect($read(null))->toBeNull()
        ->and($read($large))->toBe($large)
        ->and($read('small'))->toBe('small')
        ->and($read('cached'))->toBe('small');

    $repository->provider = GitProvider::Git;
    expect($read('local'))->toBe('local')
        ->and($read('again'))->toBe('again');
});

it('evicts the oldest entry in a full bucket without confusing paths', function () {
    $repository = Repository::factory()->github()->create();
    $cache = app(RepositoryFileCache::class);
    $read = fn (string $path, string $contents) => $cache->remember($repository, $this->commit, $path, fn () => $contents);

    // All three paths hash to the same bucket for this commit.
    expect($read('path-62', 'a'))->toBe('a')
        ->and($read('path-81', 'b'))->toBe('b')
        ->and($read('path-108', 'c'))->toBe('c')
        ->and($read('path-81', 'unexpected'))->toBe('b')
        ->and($read('path-62', 'refetched'))->toBe('refetched');
});
