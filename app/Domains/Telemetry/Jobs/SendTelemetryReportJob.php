<?php

namespace App\Domains\Telemetry\Jobs;

use App\Domains\Telemetry\Actions\BuildTelemetryReportAction;
use App\Domains\Telemetry\Actions\ClaimTelemetryReportAction;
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

    /**
     * Below the scheduler's shortest interval (24 hours minus its delay of up
     * to 15 minutes), so a scheduled report is never skipped, yet a report the
     * request fallback just sent isn't sent twice.
     */
    private const int MINIMUM_HOURS_BETWEEN_REPORTS = 20;

    public function handle(
        IsTelemetryEnabledAction $isTelemetryEnabledAction,
        ClaimTelemetryReportAction $claimTelemetryReportAction,
        BuildTelemetryReportAction $buildTelemetryReportAction,
        SendTelemetryReportAction $sendTelemetryReportAction,
    ): void {
        if (! $isTelemetryEnabledAction->handle() || ! $claimTelemetryReportAction->handle(self::MINIMUM_HOURS_BETWEEN_REPORTS)) {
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
