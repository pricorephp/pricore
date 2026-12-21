<?php

namespace App\Domains\Security\Contracts\Data;

use App\Models\AdvisorySyncMetadata;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class AdvisorySyncStatusData extends Data
{
    /** Three missed runs of the four-hourly schedule. */
    private const int STALE_AFTER_HOURS = 12;

    private const int MALWARE_LIST_STALE_AFTER_HOURS = 6;

    public function __construct(
        public ?string $lastSyncedAt,
        public bool $isStale,
        public bool $lastSyncFailed,
        public bool $isMalwareListStale,
    ) {}

    public static function current(): self
    {
        $syncMetadata = AdvisorySyncMetadata::first();
        $lastSyncedAt = $syncMetadata?->last_synced_at;

        return new self(
            lastSyncedAt: $lastSyncedAt?->toISOString(),
            isStale: $lastSyncedAt !== null && $lastSyncedAt->lt(now()->subHours(self::STALE_AFTER_HOURS)),
            lastSyncFailed: $syncMetadata?->last_failed_at !== null,
            isMalwareListStale: ! $syncMetadata?->malware_synced_at?->gt(now()->subHours(self::MALWARE_LIST_STALE_AFTER_HOURS)),
        );
    }
}
