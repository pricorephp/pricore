<?php

namespace App\Domains\Composer\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

class ResolveBaseUrlFirstServedAction
{
    /** Raise when the metadata format changes, so clients refetch what they cached. */
    private const int FORMAT_VERSION = 2;

    /**
     * When the registry was first served under its current base URL.
     *
     * Composer metadata embeds absolute URLs, but Composer revalidates its cache
     * with If-Modified-Since only. Counting this moment into Last-Modified makes
     * clients refetch once after APP_URL changes instead of getting a 304 that
     * keeps the old host. A cleared cache only costs every client one refetch.
     */
    public function handle(): CarbonImmutable
    {
        $timestamp = Cache::rememberForever(
            'composer:base-url-first-served:'.sha1(url('/').'|'.self::FORMAT_VERSION),
            fn (): int => now()->getTimestamp(),
        );

        return CarbonImmutable::createFromTimestamp($timestamp);
    }
}
