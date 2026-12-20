<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['pricore.telemetry.enabled' => true]);
    fakeTelemetryCloud(false);
});

it('prints the report without sending it', function () {
    Http::fake();

    expect(Artisan::call('pricore:telemetry'))->toBe(0)
        ->and(Artisan::output())
        ->toContain('"schema": 1')
        ->toContain('"downloads_30d": "0"');

    Http::assertNothingSent();
});

it('says when telemetry is off', function () {
    Http::fake();
    config(['pricore.telemetry.enabled' => false]);

    expect(Artisan::call('pricore:telemetry', ['--send' => true]))->toBe(0)
        ->and(Artisan::output())
        ->toMatch('/Telemetry \.+ off/')
        ->toContain('Telemetry is off, so nothing was sent.');

    Http::assertNothingSent();
});

it('sends the report with --send', function () {
    Http::fake(['telemetry.pricore.dev/*' => Http::response(null, 204)]);

    $this->artisan('pricore:telemetry', ['--send' => true])
        ->expectsOutputToContain('The report was sent.')
        ->assertSuccessful();

    Http::assertSentCount(1);
});

it('fails when the service rejects the report', function () {
    Http::fake(['telemetry.pricore.dev/*' => Http::response(['error' => 'invalid_report', 'fields' => ['os']], 422)]);

    $this->artisan('pricore:telemetry', ['--send' => true])
        ->expectsOutputToContain('The report could not be sent.')
        ->assertFailed();
});
