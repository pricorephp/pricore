<?php

use App\Domains\Telemetry\Actions\BuildTelemetryReportAction;
use App\Domains\Telemetry\Actions\SendTelemetryReportAction;
use App\Domains\Telemetry\Jobs\SendTelemetryReportJob;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    config([
        'pricore.telemetry.enabled' => true,
        'pricore.telemetry.endpoint' => 'https://telemetry.pricore.dev/v1/report',
    ]);

    fakeTelemetryCloud(false);
});

it('sends the report to the telemetry service', function () {
    Http::fake(['telemetry.pricore.dev/*' => Http::response(null, 204)]);

    SendTelemetryReportJob::dispatchSync();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->url() === 'https://telemetry.pricore.dev/v1/report'
        && $request['schema'] === 1
        && is_array($request['counts']));
});

it('sends nothing when telemetry is turned off', function () {
    Http::fake();
    config(['pricore.telemetry.enabled' => false]);

    SendTelemetryReportJob::dispatchSync();

    Http::assertNothingSent();
});

it('sends nothing on Pricore Cloud', function () {
    Http::fake();
    fakeTelemetryCloud(true);

    SendTelemetryReportJob::dispatchSync();

    Http::assertNothingSent();
});

it('is not retried', function () {
    expect((new SendTelemetryReportJob)->tries)->toBe(1);
});

it('returns whether the service accepted the report', function (int $status, bool $accepted) {
    Http::fake(['telemetry.pricore.dev/*' => Http::response($status === 422 ? ['error' => 'invalid_report', 'fields' => ['os']] : null, $status)]);
    Log::spy();

    $telemetryReportData = app(BuildTelemetryReportAction::class)->handle();

    expect(app(SendTelemetryReportAction::class)->handle($telemetryReportData))->toBe($accepted);

    if (! $accepted) {
        Log::shouldHaveReceived('debug')->once();
    }
})->with([
    'accepted' => [204, true],
    'invalid' => [422, false],
    'rate limited' => [429, false],
    'server error' => [500, false],
]);

it('logs at debug level and does not throw when the service is unreachable', function () {
    Http::fake(fn () => throw new ConnectionException('Connection timed out'));
    Log::spy();

    SendTelemetryReportJob::dispatchSync();

    Log::shouldHaveReceived('debug')->once();
    Log::shouldNotHaveReceived('error');
    Log::shouldNotHaveReceived('warning');
});

it('logs at debug level and does not throw when the report cannot be built', function () {
    Http::fake();
    Log::spy();
    $this->mock(BuildTelemetryReportAction::class)->shouldReceive('handle')->andThrow(new RuntimeException('Database is gone'));

    SendTelemetryReportJob::dispatchSync();

    Http::assertNothingSent();
    Log::shouldHaveReceived('debug')->once();
});

it('is scheduled daily', function () {
    $this->artisan('schedule:list')->expectsOutputToContain('send-telemetry')->assertSuccessful();
});
