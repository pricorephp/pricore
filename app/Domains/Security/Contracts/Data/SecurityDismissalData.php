<?php

namespace App\Domains\Security\Contracts\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Advisories for one package that were dismissed together.
 */
#[TypeScript]
class SecurityDismissalData extends Data
{
    /**
     * @param  array<int, string>  $uuids
     * @param  array<int, string>  $advisoryTitles
     */
    public function __construct(
        public array $uuids,
        public string $packageUuid,
        public string $packageName,
        public ?string $dependencyName,
        public array $advisoryTitles,
        public string $reasonLabel,
        public ?string $note,
        public ?string $dismissedBy,
        public string $dismissedAt,
        public ?string $expiresAt,
    ) {}
}
