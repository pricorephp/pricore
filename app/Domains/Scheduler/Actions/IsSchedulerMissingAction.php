<?php

namespace App\Domains\Scheduler\Actions;

use Illuminate\Support\Facades\Cache;

/**
 * Without the scheduler, mirrors, security advisories and other periodic work
 * silently stop. The scheduler records a heartbeat every minute; it counts as
 * missing once there has been none for ten minutes.
 */
class IsSchedulerMissingAction
{
    public const int GRACE_MINUTES = 10;

    public function handle(): bool
    {
        if (! config('pricore.scheduler.warn_when_missing')) {
            return false;
        }

        $heartbeat = Cache::get(RecordSchedulerHeartbeatAction::HEARTBEAT_KEY);

        // A heartbeat can also be missing because the cache was cleared or the
        // installation is new: start counting from when it was first missed.
        // Redis stores numbers unserialized and returns them as strings.
        $since = is_numeric($heartbeat)
            ? (int) $heartbeat
            : (int) Cache::rememberForever(RecordSchedulerHeartbeatAction::MISSING_SINCE_KEY, fn () => now()->getTimestamp());

        return now()->getTimestamp() - $since > self::GRACE_MINUTES * 60;
    }
}
