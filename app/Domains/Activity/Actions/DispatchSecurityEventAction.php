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
     * The access token authenticating the current request is always the actor,
     * since it made the change, even when a $actor user is given (such as the
     * token's owner). Otherwise the given actor, or else the signed-in user.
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
        SecurityEventOccurred::dispatch($type, $organization, $this->actor($actor), $subject, $changes);
    }

    protected function actor(User|AccessToken|null $actor): User|AccessToken|null
    {
        $accessToken = request()->attributes->get('accessToken');

        if ($accessToken instanceof AccessToken) {
            return $accessToken;
        }

        if ($actor !== null) {
            return $actor;
        }

        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }
}
