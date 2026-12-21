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
     * Whether packages can have new matches. Removed advisories take their
     * matches with them, so they need no scan.
     */
    public function requiresScan(): bool
    {
        return $this->advisoriesAdded > 0 || $this->advisoriesUpdated > 0;
    }
}
