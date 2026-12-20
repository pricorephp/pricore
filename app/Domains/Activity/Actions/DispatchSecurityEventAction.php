<?php

namespace App\Domains\Activity\Actions;

use App\Domains\Activity\Contracts\Enums\SecurityEventType;
use App\Domains\Activity\Events\SecurityEventOccurred;
use App\Models\AccessToken;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class DispatchSecurityEventAction
{
    /**
     * Without an explicit $actor, the access token authenticating the current
     * request is the actor, or else the signed-in user.
     *
     * @param  array{before?: array<string, mixed>, after?: array<string, mixed>}  $changes
     */
    public function handle(
        SecurityEventType $type,
        ?Organization $organization,
        ?Model $subject = null,
        array $changes = [],
        User|AccessToken|null $actor = null,
    ): void {
        SecurityEventOccurred::dispatch($type, $organization, $actor ?? $this->currentActor(), $subject, $changes);
    }

    protected function currentActor(): User|AccessToken|null
    {
        $accessToken = request()->attributes->get('accessToken');

        if ($accessToken instanceof AccessToken) {
            return $accessToken;
        }

        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }
}
