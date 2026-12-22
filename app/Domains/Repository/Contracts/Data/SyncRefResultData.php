<?php

namespace App\Domains\Repository\Contracts\Data;

use Spatie\LaravelData\Data;

class SyncRefResultData extends Data
{
    public function __construct(
        public int $added = 0,
        public int $updated = 0,
        public int $skipped = 0,
        public int $removed = 0,
        public int $packagesFound = 0,
        /** No package path held a composer.json at the ref */
        public bool $empty = false,
        /** @var array<int, array{package: string, version: string, reference: string, error: string}> */
        public array $distFailures = [],
        /** An archive download hit the provider's rate limit */
        public bool $distRateLimited = false,
    ) {}
}
