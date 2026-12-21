<?php

namespace App\Http\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class RegistrationCopyData extends Data
{
    /**
     * @param  array<int, string>  $highlights
     * @param  array<int, LinkData>  $links
     */
    public function __construct(
        public ?string $title,
        public ?string $description,
        public array $highlights,
        public ?string $homeUrl,
        public array $links,
        public ?string $termsUrl,
        public ?string $privacyUrl,
    ) {}

    public static function fromConfig(): self
    {
        /** @var array<int, array{label: string, url: string}> $links */
        $links = config('pricore.registration.links', []);

        return new self(
            title: config('pricore.registration.title'),
            description: config('pricore.registration.description'),
            highlights: array_values(config('pricore.registration.highlights', [])),
            homeUrl: config('pricore.registration.home_url'),
            links: array_map(fn (array $link) => new LinkData(label: $link['label'], url: $link['url']), array_values($links)),
            termsUrl: config('pricore.registration.terms_url'),
            privacyUrl: config('pricore.registration.privacy_url'),
        );
    }
}
