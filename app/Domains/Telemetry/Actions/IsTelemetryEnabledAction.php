<?php

namespace App\Domains\Telemetry\Actions;

use PricoreCloud\PricoreCloudServiceProvider;

class IsTelemetryEnabledAction
{
    public function handle(): bool
    {
        return (bool) config('pricore.telemetry.enabled') && ! $this->isCloud();
    }

    protected function isCloud(): bool
    {
        return class_exists(PricoreCloudServiceProvider::class);
    }
}
