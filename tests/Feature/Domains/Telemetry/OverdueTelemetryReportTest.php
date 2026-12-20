<?php

use App\Domains\Telemetry\Actions\ClaimTelemetryReportAction;
use App\Domains\Telemetry\Jobs\SendTelemetryReportJob;
use Illuminate\Support\Facades\Cache;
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

    $this->travel(18)->hours();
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
