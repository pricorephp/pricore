<?php

use App\Domains\Repository\Actions\CreateDistArchiveAction;
use App\Domains\Repository\Actions\RecordDistArchiveAction;
use App\Domains\Repository\Actions\RemoveDistArchiveTask;
use App\Domains\Repository\Contracts\Interfaces\GitProviderInterface;
use App\Models\Package;
use App\Models\PackageVersion;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->disk = Storage::fake('local');
    $this->package = Package::factory()->create(['name' => 'acme/package']);
    $this->branch = PackageVersion::factory()->forPackage($this->package)->devBranch()->create([
        'source_reference' => str_repeat('a', 40),
        'source_url' => 'git@github.com:acme/repo.git',
        'source_path' => 'packages/billing',
        'dist_url' => null,
    ]);
    $this->tag = PackageVersion::factory()->forPackage($this->package)->create([
        'version' => '1.0.0',
        'source_reference' => $this->branch->source_reference,
        'source_url' => $this->branch->source_url,
        'source_path' => $this->branch->source_path,
        'dist_url' => null,
    ]);
    $this->provider = Mockery::mock(GitProviderInterface::class);
    $this->createArchive = function (PackageVersion $version) {
        $archive = app(CreateDistArchiveAction::class)->handle($this->provider, $version, 'acme');
        expect($archive)->not->toBeNull();

        return app(RecordDistArchiveAction::class)->handle($version, $archive, 'acme');
    };
    $this->expectDownload = function (string $contents) {
        $this->provider->shouldReceive('downloadArchive')->once()
            ->andReturnUsing(function (string $ref, string $output) use ($contents) {
                expect(file_exists($output))->toBeFalse();

                return file_put_contents($output, $contents) !== false;
            });
    };
});

it('reuses verified contents at the same commit and keeps independent archives', function (?string $path) {
    $this->branch->update(['source_path' => $path]);
    $this->tag->update(['source_path' => $path]);
    ($this->expectDownload)('tree');
    $branch = ($this->createArchive)($this->branch);
    $tag = ($this->createArchive)($this->tag);

    expect($tag->path)->not->toBe($branch->path)
        ->and($tag->shasum)->toBe($branch->shasum)
        ->and($tag->size)->toBe($branch->size);

    app(RemoveDistArchiveTask::class)->handle($this->branch);
    $this->disk->assertMissing($branch->path);
    expect($this->disk->get($tag->path))->toBe('tree');
})->with([null, 'packages/billing']);

it('downloads a fresh archive if a sibling cannot safely be reused', function (string $change) {
    ($this->expectDownload)('tree');
    $branch = ($this->createArchive)($this->branch);

    match ($change) {
        'missing' => $this->disk->delete($branch->path),
        'corrupt' => $this->disk->put($branch->path, 'fake'),
        'truncated' => $this->disk->put($branch->path, 'x'),
        'path' => $this->tag->update(['source_path' => 'packages/Billing']),
        'root' => $this->tag->update(['source_path' => null]),
        'sha' => $this->tag->update(['source_reference' => str_repeat('a', 39).'b']),
        'repository' => $this->tag->update(['source_url' => 'git@github.com:other/repo.git']),
        'package' => $this->tag->update(['package_uuid' => Package::factory()->create()->uuid]),
        'legacy' => $this->branch->update(['dist_path' => '../untrusted.zip']),
    };

    ($this->expectDownload)('fresh');
    $tag = ($this->createArchive)($this->tag);
    expect($this->disk->get($tag->path))->toBe('fresh');
})->with(['missing', 'corrupt', 'truncated', 'path', 'root', 'sha', 'repository', 'package', 'legacy']);
