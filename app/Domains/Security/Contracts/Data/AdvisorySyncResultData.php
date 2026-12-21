<?php

namespace App\Domains\Security\Contracts\Data;

use Spatie\LaravelData\Data;

class AdvisorySyncResultData extends Data
{
    public function __construct(
        public int $advisoriesAdded,
        public int $advisoriesUpdated,
        public int $advisoriesRemoved = 0,
    ) {}

    public function total(): int
    {
        return $this->advisoriesAdded + $this->advisoriesUpdated;
    }

    /**
     * Whether matches can have changed. Removed advisories take their own
     * matches with them, but can also change which version resolves others.
     */
    public function requiresScan(): bool
    {
        return $this->total() > 0 || $this->advisoriesRemoved > 0;
    }
}
