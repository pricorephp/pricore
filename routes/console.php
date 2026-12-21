<?php

use App\Domains\Mirror\Jobs\SyncMirrorJob;
use App\Domains\Repository\Services\GitCloneCache;
use App\Domains\Scheduler\Actions\RecordSchedulerHeartbeatAction;
use App\Domains\Security\Jobs\SyncMalwareListJob;
use App\Domains\Telemetry\Actions\DispatchScheduledTelemetryReportAction;
use App\Models\Mirror;
use Illuminate\Support\Facades\Schedule;

Schedule::call(function () {
    Mirror::each(fn (Mirror $mirror) => SyncMirrorJob::dispatch($mirror));
})->everyFourHours()->name('sync-mirrors');

Schedule::command('security:sync-advisories')->everyFourHours()->name('sync-advisories');

// Packagist asks to stay away from the whole hour. The minute differs per
// installation, so they don't all fetch the list at once.
$malwareListMinute = 1 + crc32((string) config('app.key')) % 14;

Schedule::job(new SyncMalwareListJob)->cron("{$malwareListMinute}-59/15 * * * *")->name('sync-malware-list');

Schedule::command('passport:purge')->daily()->name('purge-oauth-tokens');

Schedule::call(fn () => app(GitCloneCache::class)->prune())->hourly()->name('prune-git-clones');

Schedule::call(fn () => app(DispatchScheduledTelemetryReportAction::class)->handle())->hourly()->name('send-telemetry');

Schedule::call(fn () => app(RecordSchedulerHeartbeatAction::class)->handle())->everyMinute()->name('scheduler-heartbeat');
