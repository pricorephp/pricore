<?php

namespace App\Domains\Telemetry\Actions;

use App\Domains\Telemetry\Jobs\SendTelemetryReportJob;
use Illuminate\Support\Facades\Cache;

/**
 * Sends the daily report on installations that don't run the scheduler. It
 * only fires when the scheduled report is overdue, and checks at most once an
 * hour so requests don't touch the database or fill an unworked queue.
 */
class DispatchOverdueTelemetryReportAction
{
    public const int OVERDUE_AFTER_HOURS = 25;

    private const string CHECK_KEY = 'pricore.telemetry:overdue-check';

    public function __construct(
        protected IsTelemetryEnabledAction $isTelemetryEnabledAction,
    ) {}

    public function handle(): void
    {
        if (! $this->isTelemetryEnabledAction->handle() || ! Cache::add(self::CHECK_KEY, true, now()->addHour())) {
            return;
        }

        $lastReportedAt = ClaimTelemetryReportAction::lastReportedAt();

        if ($lastReportedAt !== null && $lastReportedAt->greaterThan(now()->subHours(self::OVERDUE_AFTER_HOURS))) {
            return;
        }

        SendTelemetryReportJob::dispatch();
    }
}
