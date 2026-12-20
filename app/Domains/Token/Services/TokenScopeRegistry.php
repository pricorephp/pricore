<?php

namespace App\Domains\Token\Services;

use App\Domains\Token\Contracts\Enums\TokenScope;
use Illuminate\Container\Attributes\Singleton;
use InvalidArgumentException;

/**
 * REST API scopes registered by installed packages, in addition to the ones in
 * TokenScope. They are offered when creating tokens, stored like the built-in
 * scopes and enforced by the `scope:` middleware.
 */
#[Singleton]
class TokenScopeRegistry
{
    /** @var array<string, string> */
    protected array $scopes = [];

    public function register(string $value, string $label): void
    {
        if (TokenScope::tryFrom($value) !== null) {
            throw new InvalidArgumentException("The '{$value}' scope is built in and cannot be registered.");
        }

        $this->scopes[$value] = $label;
    }

    /**
     * @return array<string, string>
     */
    public function registered(): array
    {
        return $this->scopes;
    }

    /**
     * Every scope a token can hold: the built-in ones followed by the registered ones.
     *
     * @return array<int, string>
     */
    public function values(): array
    {
        return [...array_column(TokenScope::cases(), 'value'), ...array_keys($this->scopes)];
    }

    public function exists(string $value): bool
    {
        return TokenScope::tryFrom($value) !== null || array_key_exists($value, $this->scopes);
    }

    public function isApiScope(string $value): bool
    {
        return TokenScope::tryFrom($value)?->isApiScope() ?? array_key_exists($value, $this->scopes);
    }
}
