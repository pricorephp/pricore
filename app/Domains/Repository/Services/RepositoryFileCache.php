<?php

namespace App\Domains\Repository\Services;

use App\Domains\Repository\Contracts\Enums\GitProvider;
use App\Models\Repository;
use Closure;
use Illuminate\Support\Facades\Cache;

class RepositoryFileCache
{
    private const int MAX_BYTES = 16 * 1024;

    /**
     * Reuse the file bytes, never the parsed metadata, since two tags pointing
     * at the same commit release different versions. A missing file may mean
     * the provider lost access, so always retry it.
     *
     * @param  Closure(): ?string  $read
     */
    public function remember(Repository $repository, string $commit, string $path, Closure $read): ?string
    {
        if ($repository->provider === GitProvider::Git || ! preg_match('/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/', $commit)) {
            return $read();
        }

        // A first sync can visit thousands of commits. Keep only the last
        // two files per bucket (256 buckets, at most 8 MiB per repository).
        $id = hash('sha256', $commit.'|'.$path);
        $key = 'repository-files:'.$repository->uuid.':'.substr($id, 0, 2);
        $files = Cache::get($key, []);

        if (is_array($files) && is_string($files[$id] ?? null)) {
            return $files[$id];
        }

        $contents = $read();

        if ($contents !== null && strlen($contents) <= self::MAX_BYTES) {
            $previous = is_array($files) ? array_slice($files, 0, 1, true) : [];
            Cache::put($key, [$id => $contents] + $previous, now()->addMinutes(15));
        }

        return $contents;
    }
}
