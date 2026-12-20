<?php

namespace App\Domains\Composer\Actions;

use App\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

class ResolvePackagesJsonLastModifiedAction
{
    /**
     * A Last-Modified value that identifies one packages.json body.
     *
     * Composer revalidates packages.json with If-Modified-Since only, and the
     * body differs per actor when some packages are hidden from them. One
     * timestamp that only moves forward can't tell those bodies apart, so a
     * client could keep a list it cached for another token, or one from
     * before a package became visible to it. Every distinct body gets its own
     * second instead, and only an exact match earns a 304. An expired or
     * cleared entry only costs every client one refetch.
     */
    public function handle(Organization $organization, string $bodyHash): CarbonImmutable
    {
        $timestamp = Cache::remember(
            "composer:packages-json:{$organization->uuid}:{$bodyHash}",
            now()->addDays(30),
            fn (): int => $this->nextTimestamp($organization),
        );

        return CarbonImmutable::createFromTimestamp($timestamp);
    }

    private function nextTimestamp(Organization $organization): int
    {
        $latestKey = "composer:packages-json:{$organization->uuid}:latest";

        return Cache::lock("{$latestKey}:lock", 5)->block(5, function () use ($latestKey): int {
            $timestamp = max(now()->getTimestamp(), (int) Cache::get($latestKey, 0) + 1);

            Cache::forever($latestKey, $timestamp);

            return $timestamp;
        });
    }
}
