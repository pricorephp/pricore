<?php

namespace App\Domains\Scheduler\Actions;

use Illuminate\Support\Facades\Cache;

class RecordSchedulerHeartbeatAction
{
    public const string HEARTBEAT_KEY = 'pricore.scheduler:heartbeat';

    public const string MISSING_SINCE_KEY = 'pricore.scheduler:missing-since';

    public function handle(): void
    {
        Cache::forever(self::HEARTBEAT_KEY, now()->getTimestamp());
        Cache::forget(self::MISSING_SINCE_KEY);
    }
}
