<?php

namespace App\Domains\Repository\Contracts\Enums;

enum WebhookRegistrationStatus: string
{
    case Registered = 'registered';
    case Queued = 'queued';
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Registered => 'Registered',
            self::Queued => 'Queued',
            self::Failed => 'Failed',
        };
    }
}
