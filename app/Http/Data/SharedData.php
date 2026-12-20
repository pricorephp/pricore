<?php

namespace App\Http\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class SharedData extends Data
{
    public function __construct(
        public string $name,
        public ?string $version,
        public AuthData $auth,
        public ?RecentlyVisitedData $recentlyVisited,
        public bool $sidebarOpen,
        public bool $schedulerMissing,
        public ?FlashData $flash,
    ) {}
}
