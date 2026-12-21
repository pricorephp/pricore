<?php

namespace App\Domains\Repository\Services;

use App\Domains\Repository\Services\GitRemotes\ResolvedGitRemote;
use App\Models\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

class GitCloneCache
{
    private const LOCK = 'git-clone-cache';

    private const ACTIVE = '/^([a-f0-9]{64})-(\d+)-[a-f0-9]{32}$/D';

    /**
     * Only idle clones are eligible for eviction. Move a hit into a unique
     * working directory before fetching so two batches never share a writer.
     */
    public function checkout(Repository $repository, ResolvedGitRemote $remote): string
    {
        if (! $this->enabled() || $remote->httpCredentials() !== null
            || strpbrk($remote->url, '?#') !== false || parse_url($remote->url, PHP_URL_PASS) !== null) {
            return storage_path("app/git-clones/{$repository->uuid}");
        }

        $key = hash('sha256', implode("\0", [
            $repository->organization_uuid, $repository->uuid, $repository->repo_identifier,
            $repository->ssh_key_uuid, $remote->url,
        ]));
        $path = storage_path('app/git-clones/'.$key.'-'.now()->getTimestamp().'-'.bin2hex(random_bytes(16)));

        Cache::lock(self::LOCK, 60)->get(function () use ($key, $path) {
            foreach ($this->entries() as $entry) {
                if ($entry['key'] === $key && $entry['time'] > $this->cutoff() && $entry['size'] <= $this->budget()) {
                    File::moveDirectory($entry['path'], $path);

                    return;
                }
            }
        });

        return $path;
    }

    /** Return false when the caller should delete the working directory. */
    public function store(string $path): bool
    {
        if (! $this->enabled() || dirname($path) !== storage_path('app/git-clones') || is_link($path)
            || ! preg_match(self::ACTIVE, basename($path), $matches)) {
            return false;
        }

        $size = 0;
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS));
        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            $size += $file->getSize();
            if ($file->isLink() || $size > $this->budget()) {
                return false;
            }
        }

        $key = $matches[1];

        return Cache::lock(self::LOCK, 60)->get(function () use ($key, $size, $path): bool {
            File::ensureDirectoryExists($this->directory(), 0700, true);
            $this->evict($this->budget() - $size, $key);

            return File::moveDirectory($path, $this->directory().'/'.now()->getTimestamp()."-{$key}-{$size}");
        });
    }

    public function prune(): void
    {
        if (is_dir($this->directory())) {
            Cache::lock(self::LOCK, 60)->get(fn () => $this->evict($this->budget()));
        }

        // A killed worker can leave a unique working directory behind. Ref
        // jobs expire after six hours. Leave a full day for the batch to end.
        foreach (glob(storage_path('app/git-clones/*'), GLOB_ONLYDIR) ?: [] as $path) {
            if (preg_match(self::ACTIVE, basename($path), $matches) && ! is_link($path) && (int) $matches[2] < now()->subDay()->getTimestamp()) {
                File::deleteDirectory($path);
            }
        }
    }

    private function evict(int $remaining, ?string $replaced = null): void
    {
        foreach ($this->entries() as $entry) {
            if (! $this->enabled() || $entry['key'] === $replaced || $entry['time'] <= $this->cutoff() || $entry['size'] > $remaining) {
                File::deleteDirectory($entry['path']);

                continue;
            }

            $remaining -= $entry['size'];
        }
    }

    /**
     * Idle clones are immutable. Record their size at check-in so an eviction
     * only needs the top-level directory names, newest first.
     *
     * @return iterable<array{key: string, time: int, size: int, path: string}>
     */
    private function entries(): iterable
    {
        $paths = glob($this->directory().'/*', GLOB_ONLYDIR) ?: [];
        rsort($paths, SORT_STRING);

        foreach ($paths as $path) {
            if (! is_link($path) && preg_match('/^(\d+)-([a-f0-9]{64})-(\d+)$/D', basename($path), $matches)) {
                yield ['key' => $matches[2], 'time' => (int) $matches[1], 'size' => (int) $matches[3], 'path' => $path];
            }
        }
    }

    private function directory(): string
    {
        return storage_path('app/git-clones/idle');
    }

    private function enabled(): bool
    {
        return config('pricore.git.clone_cache_minutes') > 0 && $this->budget() > 0;
    }

    private function cutoff(): int
    {
        return now()->subMinutes((int) config('pricore.git.clone_cache_minutes'))->getTimestamp();
    }

    private function budget(): int
    {
        return (int) config('pricore.git.clone_cache_max_mb') * 1024 * 1024;
    }
}
