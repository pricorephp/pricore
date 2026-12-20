<?php

namespace App\Domains\Telemetry\Jobs;

use App\Domains\Telemetry\Actions\BuildTelemetryReportAction;
use App\Domains\Telemetry\Actions\IsTelemetryEnabledAction;
use App\Domains\Telemetry\Actions\SendTelemetryReportAction;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendTelemetryReportJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function handle(
        IsTelemetryEnabledAction $isTelemetryEnabledAction,
        BuildTelemetryReportAction $buildTelemetryReportAction,
        SendTelemetryReportAction $sendTelemetryReportAction,
    ): void {
        if (! $isTelemetryEnabledAction->handle()) {
            return;
        }

        // A failure here is logged rather than reported: telemetry must never surface as an error.
        try {
            $sendTelemetryReportAction->handle($buildTelemetryReportAction->handle());
        } catch (Throwable $exception) {
            Log::debug('Pricore telemetry report could not be built', ['message' => $exception->getMessage()]);
        }
    }
}
