<?php

namespace App\Http\Data;

use App\Domains\Organization\Contracts\Data\OrganizationNoticeData;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class SharedData extends Data
{
    /**
     * @param  array<int, OrganizationNoticeData>  $organizationNotices
     */
    public function __construct(
        public string $name,
        public ?string $version,
        public AuthData $auth,
        public ?RecentlyVisitedData $recentlyVisited,
        public array $organizationNotices,
        public bool $sidebarOpen,
        public bool $schedulerMissing,
        public ?FlashData $flash,
    ) {}
}
