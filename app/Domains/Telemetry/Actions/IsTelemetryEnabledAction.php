<?php

namespace App\Domains\Telemetry\Actions;

class IsTelemetryEnabledAction
{
    public function handle(): bool
    {
        return (bool) config('pricore.telemetry.enabled');
    }
}
