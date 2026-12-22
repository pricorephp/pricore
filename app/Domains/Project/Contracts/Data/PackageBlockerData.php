<?php

namespace App\Domains\Project\Contracts\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * An installed package whose requirement only allows affected versions.
 */
#[TypeScript]
class PackageBlockerData extends Data
{
    public function __construct(
        /** Null when the viewer has no access to the package */
        public ?string $name,
        public string $constraint,
        /** The required name when the vulnerable package replaces it */
        public ?string $as = null,
        /** Set for the organization's own packages, whose maintainers can allow a fixed version */
        public ?string $ownPackageUuid = null,
    ) {}
}
