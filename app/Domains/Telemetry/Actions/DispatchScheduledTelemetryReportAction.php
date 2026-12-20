<?php

namespace App\Domains\Telemetry\Actions;

use App\Domains\Telemetry\Jobs\SendTelemetryReportJob;

/**
 * Runs every hour and queues the report in this installation's own hour of the
 * day, derived from its instance ID, so installations don't all report at
 * once. The delay within the hour stays within what every queue driver
 * accepts: Amazon SQS rejects delays over 15 minutes.
 */
class DispatchScheduledTelemetryReportAction
{
    private const int MAX_DELAY_SECONDS = 900;

    public function __construct(
        protected IsTelemetryEnabledAction $isTelemetryEnabledAction,
        protected ResolveInstanceIdAction $resolveInstanceIdAction,
    ) {}

    public function handle(): void
    {
        if (! $this->isTelemetryEnabledAction->handle() || now()->hour !== $this->reportHour()) {
            return;
        }

        SendTelemetryReportJob::dispatch()->delay(now()->addSeconds(random_int(0, self::MAX_DELAY_SECONDS)));
    }

    public function reportHour(): int
    {
        return (int) hexdec(substr($this->resolveInstanceIdAction->handle(), 0, 6)) % 24;
    }
}
