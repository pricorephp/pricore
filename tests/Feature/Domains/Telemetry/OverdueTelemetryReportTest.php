<?php

use App\Domains\Telemetry\Actions\ClaimTelemetryReportAction;
use App\Domains\Telemetry\Actions\DispatchScheduledTelemetryReportAction;
use App\Domains\Telemetry\Jobs\SendTelemetryReportJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config(['pricore.telemetry.enabled' => true]);
    fakeTelemetryCloud(false);
});

it('claims a report once until enough time has passed', function () {
    $claimTelemetryReportAction = app(ClaimTelemetryReportAction::class);

    expect($claimTelemetryReportAction->handle(17))->toBeTrue()
        ->and($claimTelemetryReportAction->handle(17))->toBeFalse();

    $this->travel(16)->hours();
    expect($claimTelemetryReportAction->handle(17))->toBeFalse();

    $this->travel(2)->hours();
    expect($claimTelemetryReportAction->handle(17))->toBeTrue()
        ->and($claimTelemetryReportAction->handle(17))->toBeFalse();
});

it('sends one report when the scheduler and the fallback both dispatch it', function () {
    Http::fake(['telemetry.pricore.dev/*' => Http::response(null, 204)]);

    SendTelemetryReportJob::dispatchSync();
    SendTelemetryReportJob::dispatchSync();

    Http::assertSentCount(1);

    $this->travel(21)->hours();
    SendTelemetryReportJob::dispatchSync();

    Http::assertSentCount(2);
});

it('dispatches the report after a request when none was ever sent', function () {
    Queue::fake();

    $this->get('/up')->assertSuccessful();

    Queue::assertPushed(SendTelemetryReportJob::class, 1);
});

it('dispatches the report after a request when the scheduled one is overdue', function () {
    Queue::fake();
    app(ClaimTelemetryReportAction::class)->handle(17);

    $this->travel(26)->hours();
    $this->get('/up');

    Queue::assertPushed(SendTelemetryReportJob::class, 1);
});

it('leaves the report to the scheduler while it is on time', function () {
    Queue::fake();
    app(ClaimTelemetryReportAction::class)->handle(17);

    $this->travel(24)->hours();
    $this->get('/up');

    Queue::assertNothingPushed();
});

it('checks at most once an hour', function () {
    Queue::fake();

    $this->get('/up');
    $this->get('/up');
    $this->get('/up');

    Queue::assertPushed(SendTelemetryReportJob::class, 1);

    // Without a queue worker the first job never runs; the next check dispatches again.
    Cache::forget('pricore.telemetry:overdue-check');
    $this->get('/up');

    Queue::assertPushed(SendTelemetryReportJob::class, 2);
});

it('dispatches nothing after a request when telemetry is off', function () {
    Queue::fake();
    config(['pricore.telemetry.enabled' => false]);

    $this->get('/up');

    Queue::assertNothingPushed();
});

it('dispatches nothing after a request on Pricore Cloud', function () {
    Queue::fake();
    fakeTelemetryCloud(true);

    $this->get('/up');

    Queue::assertNothingPushed();
});

it('queues the scheduled report in the installation\'s own hour, within a delay every queue accepts', function () {
    Queue::fake();
    $dispatchScheduledTelemetryReportAction = app(DispatchScheduledTelemetryReportAction::class);
    $reportHour = $dispatchScheduledTelemetryReportAction->reportHour();

    $this->travelTo(now()->startOfDay()->addHours(($reportHour + 1) % 24));
    $dispatchScheduledTelemetryReportAction->handle();
    Queue::assertNothingPushed();

    $this->travelTo(now()->startOfDay()->addHours($reportHour));
    $dispatchScheduledTelemetryReportAction->handle();
    Queue::assertPushed(SendTelemetryReportJob::class, fn (SendTelemetryReportJob $job) => $job->delay instanceof DateTimeInterface
        && $job->delay->getTimestamp() - now()->getTimestamp() <= 900);
});

it('spreads installations over the day', function () {
    $hours = collect(range(1, 200))->map(function () {
        DB::table('instance_settings')->delete();

        return app(DispatchScheduledTelemetryReportAction::class)->reportHour();
    });

    expect($hours->unique()->count())->toBeGreaterThan(20)
        ->and($hours->min())->toBeGreaterThanOrEqual(0)
        ->and($hours->max())->toBeLessThanOrEqual(23);
});

it('does not create an instance ID while telemetry is off', function () {
    Queue::fake();
    config(['pricore.telemetry.enabled' => false]);

    app(DispatchScheduledTelemetryReportAction::class)->handle();

    Queue::assertNothingPushed();
    expect(DB::table('instance_settings')->where('key', 'instance_id')->exists())->toBeFalse();
});
