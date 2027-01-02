<?php

namespace App\Domains\Repository\Contracts\Data;

use Carbon\CarbonImmutable;

readonly class CommitData
{
    public function __construct(
        public string $sha,
        public ?CarbonImmutable $committedAt,
    ) {}
}
