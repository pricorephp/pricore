<?php

namespace App\Domains\Telemetry\Commands;

use App\Domains\Telemetry\Actions\BuildTelemetryReportAction;
use App\Domains\Telemetry\Actions\IsTelemetryEnabledAction;
use App\Domains\Telemetry\Actions\SendTelemetryReportAction;
use Illuminate\Console\Command;

class TelemetryCommand extends Command
{
    protected $signature = 'pricore:telemetry {--send : Send the report now}';

    protected $description = 'Show the anonymous telemetry report Pricore sends once a day';

    public function handle(
        IsTelemetryEnabledAction $isTelemetryEnabledAction,
        BuildTelemetryReportAction $buildTelemetryReportAction,
        SendTelemetryReportAction $sendTelemetryReportAction,
    ): int {
        $isEnabled = $isTelemetryEnabledAction->handle();

        $this->components->twoColumnDetail('Telemetry', $isEnabled ? '<fg=green>on</>' : '<fg=yellow>off</>');
        $this->components->twoColumnDetail('Endpoint', (string) config('pricore.telemetry.endpoint'));
        $this->newLine();

        $telemetryReportData = $buildTelemetryReportAction->handle();

        $this->line((string) json_encode($telemetryReportData->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        if (! $this->option('send')) {
            return self::SUCCESS;
        }

        $this->newLine();

        if (! $isEnabled) {
            $this->components->warn('Telemetry is off, so nothing was sent.');

            return self::SUCCESS;
        }

        if (! $sendTelemetryReportAction->handle($telemetryReportData)) {
            $this->components->error('The report could not be sent. Run with LOG_LEVEL=debug for details.');

            return self::FAILURE;
        }

        $this->components->info('The report was sent.');

        return self::SUCCESS;
    }
}
