<?php

namespace App\Models;

use App\Domains\Activity\Contracts\Enums\SecurityEventType;
use App\Domains\Activity\Events\SecurityEventOccurred;
use App\Domains\Token\Contracts\Enums\TokenScope;
use App\Domains\Token\Services\TokenScopeRegistry;
use App\Models\Concerns\HasUuids;
use App\Models\Pivots\OrganizationUserPivot;
use Database\Factories\AccessTokenFactory;
use Eloquent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $uuid
 * @property string|null $organization_uuid
 * @property string|null $user_uuid
 * @property string|null $name
 * @property string $token_hash
 * @property array<array-key, mixed>|null $scopes
 * @property Carbon|null $last_used_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Organization|null $organization
 * @property-read User|null $user
 *
 * @method static AccessTokenFactory factory($count = null, $state = [])
 * @method static Builder<static>|AccessToken forOrganization(Organization $organization)
 * @method static Builder<static>|AccessToken newModelQuery()
 * @method static Builder<static>|AccessToken newQuery()
 * @method static Builder<static>|AccessToken query()
 * @method static Builder<static>|AccessToken valid()
 * @method static Builder<static>|AccessToken whereCreatedAt($value)
 * @method static Builder<static>|AccessToken whereExpiresAt($value)
 * @method static Builder<static>|AccessToken whereLastUsedAt($value)
 * @method static Builder<static>|AccessToken whereName($value)
 * @method static Builder<static>|AccessToken whereOrganizationUuid($value)
 * @method static Builder<static>|AccessToken whereScopes($value)
 * @method static Builder<static>|AccessToken whereTokenHash($value)
 * @method static Builder<static>|AccessToken whereUpdatedAt($value)
 * @method static Builder<static>|AccessToken whereUserUuid($value)
 * @method static Builder<static>|AccessToken whereUuid($value)
 *
 * @mixin Eloquent
 */
class AccessToken extends Model
{
    /** @use HasFactory<AccessTokenFactory> */
    use HasFactory, HasUuids;

    protected $guarded = ['uuid'];

    /**
     * Whether the token's user is read-only per organization uuid, looked up
     * once per token instance.
     *
     * @var array<string, bool>
     */
    protected array $readOnlyInOrganizations = [];

    protected $hidden = [
        'token_hash',
    ];

    protected $casts = [
        'scopes' => 'array',
        'last_used_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_uuid', 'uuid');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_uuid', 'uuid');
    }

    public function validateToken(string $plainToken): bool
    {
        return hash('sha256', $plainToken) === $this->token_hash;
    }

    public function isExpired(): bool
    {
        return $this->expires_at && $this->expires_at->isPast();
    }

    public function isValid(): bool
    {
        return ! $this->isExpired();
    }

    /**
     * Tokens created before scopes were enforced have none stored and can only install packages.
     */
    public function hasScope(TokenScope|string $scope): bool
    {
        $value = $scope instanceof TokenScope ? $scope->value : $scope;

        return in_array($value, $this->scopes ?? [TokenScope::Composer->value], true);
    }

    public function hasApiAccess(): bool
    {
        $tokenScopeRegistry = app(TokenScopeRegistry::class);

        foreach ($this->scopes ?? [] as $scope) {
            if (is_string($scope) && $tokenScopeRegistry->isApiScope($scope)) {
                return true;
            }
        }

        return false;
    }

    public function hasAnyScope(TokenScope|string ...$scopes): bool
    {
        foreach ($scopes as $scope) {
            if ($this->hasScope($scope)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Like hasScope(), but a personal token acting in an organization where its
     * user is a viewer only keeps its read-only scopes there.
     */
    public function hasScopeIn(Organization $organization, TokenScope|string $scope): bool
    {
        if (! $this->hasScope($scope)) {
            return false;
        }

        return TokenScope::isReadOnly($scope) || ! $this->isReadOnlyIn($organization);
    }

    public function hasAnyScopeIn(Organization $organization, TokenScope|string ...$scopes): bool
    {
        foreach ($scopes as $scope) {
            if ($this->hasScopeIn($organization, $scope)) {
                return true;
            }
        }

        return false;
    }

    public function isReadOnlyIn(Organization $organization): bool
    {
        if ($this->user_uuid === null) {
            return false;
        }

        return $this->readOnlyInOrganizations[$organization->uuid] ??= (function () use ($organization): bool {
            /** @var User|null $member */
            $member = $organization->members()->where('user_uuid', $this->user_uuid)->first();
            $pivot = $member?->pivot;

            return $pivot instanceof OrganizationUserPivot && $pivot->role->isReadOnly();
        })();
    }

    /**
     * Composer authenticates hundreds of requests for a single install, so
     * the moment of last use is only recorded once a minute.
     */
    public function markAsUsed(): void
    {
        if ($this->last_used_at?->greaterThan(now()->subMinute())) {
            return;
        }

        $usedAt = now();
        $firstUse = $this->last_used_at === null;

        // Parallel requests all loaded the same stale moment; the condition
        // lets only the first of them write.
        $updated = static::query()
            ->whereKey($this->getKey())
            ->where(fn (Builder $query) => $query
                ->whereNull('last_used_at')
                ->orWhere('last_used_at', '<=', $usedAt->copy()->subMinute()))
            ->update(['last_used_at' => $usedAt]);

        $this->setAttribute('last_used_at', $usedAt)->syncOriginalAttribute('last_used_at');

        if ($firstUse && $updated > 0) {
            SecurityEventOccurred::dispatch(SecurityEventType::AccessTokenFirstUsed, $this->organization, $this, $this);
        }
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeValid(Builder $query): Builder
    {
        return $query->where(function (Builder $query) {
            $query->whereNull('expires_at')
                ->orWhere('expires_at', '>', now());
        });
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeForOrganization(Builder $query, Organization $organization): Builder
    {
        return $query->where('organization_uuid', $organization->uuid);
    }
}
