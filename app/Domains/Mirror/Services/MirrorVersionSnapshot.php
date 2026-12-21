<?php

namespace App\Domains\Mirror\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Metadata already validated during discovery. Keep jobs small and cap the
 * amount a single sync can leave in the cache while its workers catch up.
 */
class MirrorVersionSnapshot
{
    private const int MAX_VERSION_BYTES = 64 * 1024;

    private const int MAX_SYNC_BYTES = 16 * 1024 * 1024;

    private int $remaining = self::MAX_SYNC_BYTES;

    public function __construct(private string $syncLogUuid) {}

    /**
     * A newer sync changes the marker before reading upstream. When called
     * in a transaction the shared lock protects writes until commit.
     */
    public function isCurrent(string $mirrorUuid): bool
    {
        return DB::table('mirrors')
            ->where('uuid', $mirrorUuid)
            ->where('current_sync_uuid', $this->syncLogUuid)
            ->sharedLock()
            ->first(['uuid']) !== null;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function store(string $package, string $version, array $metadata): void
    {
        if ($this->remaining <= 0) {
            return;
        }

        $bytes = strlen(serialize($metadata));
        if ($bytes > self::MAX_VERSION_BYTES || $bytes > $this->remaining) {
            return;
        }

        $this->remaining -= $bytes;
        Cache::put($this->key($package, $version), $metadata, now()->addMinutes(30));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get(string $package, string $version): ?array
    {
        $metadata = Cache::get($this->key($package, $version));

        return is_array($metadata) ? $metadata : null;
    }

    private function key(string $package, string $version): string
    {
        return 'mirror-version:'.$this->syncLogUuid.':'.hash('sha256', $package."\0".$version);
    }
}
