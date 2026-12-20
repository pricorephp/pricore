<?php

namespace App\Domains\Telemetry\Actions;

use App\Domains\Telemetry\Contracts\Data\TelemetryReportData;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendTelemetryReportAction
{
    /**
     * Never throws: telemetry must not affect the installation.
     */
    public function handle(TelemetryReportData $telemetryReportData): bool
    {
        try {
            $response = Http::timeout(5)
                ->withUserAgent('Pricore')
                ->acceptJson()
                ->post((string) config('pricore.telemetry.endpoint'), $telemetryReportData->toArray());
        } catch (Throwable $exception) {
            Log::debug('Pricore telemetry report could not be sent', ['message' => $exception->getMessage()]);

            return false;
        }

        if ($response->status() !== 204) {
            Log::debug('Pricore telemetry report was not accepted', [
                'status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 500),
            ]);

            return false;
        }

        return true;
    }
}
