<?php

use App\Domains\Mirror\Jobs\SyncMirrorJob;
use App\Domains\Telemetry\Jobs\SendTelemetryReportJob;
use App\Models\Mirror;
use Illuminate\Support\Facades\Schedule;

Schedule::call(function () {
    Mirror::each(fn (Mirror $mirror) => SyncMirrorJob::dispatch($mirror));
})->everyFourHours()->name('sync-mirrors');

Schedule::command('security:sync-advisories')->everyFourHours()->name('sync-advisories');

Schedule::command('passport:purge')->daily()->name('purge-oauth-tokens');

// The random delay spreads installations' reports over the day.
Schedule::call(function () {
    SendTelemetryReportJob::dispatch()->delay(now()->addSeconds(random_int(0, 6 * 60 * 60)));
})->daily()->name('send-telemetry');
