<?php

namespace App\Domains\Activity\Events;

use App\Domains\Activity\Contracts\Enums\SecurityEventType;
use App\Models\AccessToken;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Security-relevant changes that neither ActivityRecorded nor a framework event
 * (such as Login, Failed or the passkey events) reports. Pricore itself does
 * not listen to it; installed packages can.
 */
class SecurityEventOccurred
{
    use Dispatchable;

    /**
     * @param  Organization|null  $organization  Null for account-level events
     * @param  array{before?: array<string, mixed>, after?: array<string, mixed>}  $changes  Never contains secrets
     */
    public function __construct(
        public SecurityEventType $type,
        public ?Organization $organization,
        public User|AccessToken|null $actor,
        public ?Model $subject = null,
        public array $changes = [],
    ) {}
}
