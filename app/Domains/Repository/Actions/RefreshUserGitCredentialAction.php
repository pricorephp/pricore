<?php

namespace App\Domains\Repository\Actions;

use App\Models\UserGitCredential;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\Token;
use TypeError;

class RefreshUserGitCredentialAction
{
    private const int LONGEST_SYNC_SECONDS = 300;

    private const int SECONDS_BETWEEN_ATTEMPTS = 30;

    /**
     * Socialite raises a TypeError when the provider answers with an error body instead of a token.
     */
    public function handle(UserGitCredential $credential): void
    {
        if (! $this->expiresDuringSync($credential)) {
            return;
        }

        try {
            Cache::lock("git-credential-refresh:{$credential->uuid}", 30)->block(20, function () use ($credential): void {
                $credential->refresh();

                if (! $this->expiresDuringSync($credential) || ! $this->mayAttemptRenewal($credential)) {
                    return;
                }

                $refreshToken = $credential->credentials['refresh_token'];

                /** @var AbstractProvider $driver */
                $driver = Socialite::driver($credential->provider->value);

                $this->store($credential, $refreshToken, $driver->refreshToken($refreshToken));
            });
        } catch (GuzzleException|LockTimeoutException|TypeError $e) {
            Log::warning('Git provider token could not be renewed', [
                'credential' => $credential->uuid,
                'provider' => $credential->provider->value,
                'exception' => $e::class,
            ]);
        }
    }

    private function store(UserGitCredential $credential, string $usedRefreshToken, Token $token): void
    {
        DB::transaction(function () use ($credential, $usedRefreshToken, $token): void {
            UserGitCredential::query()->whereKey($credential->uuid)->lockForUpdate()->first();

            $credential->refresh();

            if (($credential->credentials['refresh_token'] ?? null) !== $usedRefreshToken) {
                return;
            }

            $credential->update([
                'credentials' => [
                    ...$credential->credentials,
                    'token' => $token->token,
                    'refresh_token' => $token->refreshToken,
                    'expires_at' => now()->addSeconds($token->expiresIn)->getTimestamp(),
                ],
            ]);
        });
    }

    private function mayAttemptRenewal(UserGitCredential $credential): bool
    {
        return Cache::add("git-credential-refresh-attempt:{$credential->uuid}", true, self::SECONDS_BETWEEN_ATTEMPTS);
    }

    private function expiresDuringSync(UserGitCredential $credential): bool
    {
        return isset($credential->credentials['refresh_token'], $credential->credentials['expires_at'])
            && $credential->credentials['expires_at'] <= now()->addSeconds(self::LONGEST_SYNC_SECONDS)->getTimestamp();
    }
}
