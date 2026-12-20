<?php

use App\Domains\Mirror\Jobs\SyncMirrorJob;
use App\Domains\Scheduler\Actions\RecordSchedulerHeartbeatAction;
use App\Models\Mirror;
use Illuminate\Support\Facades\Schedule;

Schedule::call(function () {
    Mirror::each(fn (Mirror $mirror) => SyncMirrorJob::dispatch($mirror));
})->everyFourHours()->name('sync-mirrors');

Schedule::command('security:sync-advisories')->everyFourHours()->name('sync-advisories');

Schedule::command('passport:purge')->daily()->name('purge-oauth-tokens');

Schedule::call(fn () => app(RecordSchedulerHeartbeatAction::class)->handle())->everyMinute()->name('scheduler-heartbeat');
