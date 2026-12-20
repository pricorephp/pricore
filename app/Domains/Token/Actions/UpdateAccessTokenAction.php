<?php

namespace App\Domains\Token\Actions;

use App\Domains\Activity\Actions\DispatchSecurityEventAction;
use App\Domains\Activity\Actions\RecordActivityTask;
use App\Domains\Activity\Contracts\Enums\ActivityType;
use App\Domains\Activity\Contracts\Enums\SecurityEventType;
use App\Domains\Token\Contracts\Enums\TokenScope;
use App\Models\AccessToken;
use App\Models\User;

class UpdateAccessTokenAction
{
    public function __construct(
        protected RecordActivityTask $recordActivity,
        protected DispatchSecurityEventAction $dispatchSecurityEventAction,
    ) {}

    /**
     * Update a token's name and (optionally) its scopes. A null $scopes leaves
     * the existing scopes untouched; an array replaces them.
     *
     * @param  array<int, TokenScope|string>|null  $scopes
     */
    public function handle(AccessToken $accessToken, string $name, ?array $scopes = null, ?User $actor = null): AccessToken
    {
        $scopesBefore = $accessToken->scopes ?? [TokenScope::Composer->value];
        $scopesAfter = $scopes !== null ? TokenScope::normalize($scopes) : null;

        $attributes = ['name' => $name];

        if ($scopesAfter !== null) {
            $attributes['scopes'] = $scopesAfter;
        }

        $accessToken->update($attributes);

        if ($scopesAfter !== null && ! $this->sameScopes($scopesBefore, $scopesAfter)) {
            $this->dispatchSecurityEventAction->handle(
                type: SecurityEventType::AccessTokenScopesChanged,
                organization: $accessToken->organization,
                subject: $accessToken,
                changes: ['before' => ['scopes' => $scopesBefore], 'after' => ['scopes' => $scopesAfter]],
                actor: $actor,
            );
        }

        if ($accessToken->organization) {
            $this->recordActivity->handle(
                organization: $accessToken->organization,
                type: ActivityType::TokenUpdated,
                subject: $accessToken,
                actor: $actor ?? auth()->user(),
                properties: ['name' => $accessToken->name],
            );
        }

        return $accessToken;
    }

    /**
     * @param  array<array-key, mixed>  $before
     * @param  array<int, string>  $after
     */
    protected function sameScopes(array $before, array $after): bool
    {
        sort($before);
        sort($after);

        return $before === $after;
    }
}
