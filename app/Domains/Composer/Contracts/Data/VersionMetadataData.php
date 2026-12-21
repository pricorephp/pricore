<?php

namespace App\Domains\Composer\Contracts\Data;

use App\Models\PackageVersion;
use Spatie\LaravelData\Data;

class VersionMetadataData extends Data
{
    /**
     * @param  array<string, mixed>  $composerJson
     */
    public function __construct(
        public string $name,
        public string $version,
        public string $versionNormalized,
        public array $composerJson,
        public ?SourceData $source = null,
        public ?SourceData $dist = null,
        public ?string $time = null,
        public ?string $publishedTime = null,
    ) {}

    public static function fromPackageVersion(PackageVersion $version): self
    {
        $distUrl = $version->distDownloadUrl();

        return new self(
            name: $version->package->name,
            version: $version->version,
            versionNormalized: $version->normalized_version,
            composerJson: $version->composer_json,
            // A subdirectory package cannot be installed from source: Composer would
            // check out the whole repository and read its root composer.json.
            // Mirrored versions keep the upstream source, which need not be Git
            // and whose reference is stored hashed when it is not a commit hash.
            source: $version->source_url && $version->source_reference && $version->source_path === null && $version->package->mirror_uuid === null ? new SourceData(
                type: 'git',
                url: $version->source_url,
                reference: $version->source_reference,
            ) : null,
            dist: $distUrl ? new SourceData(
                type: 'zip',
                url: $distUrl,
                reference: $version->source_reference,
                shasum: $version->dist_shasum,
            ) : null,
            time: $version->released_at?->toIso8601String(),
            publishedTime: ($version->published_at ?? $version->released_at)?->toIso8601String(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $metadata = $this->composerJson;

        $metadata['name'] = $this->name;
        $metadata['version'] = $this->version;
        $metadata['version_normalized'] = $this->versionNormalized;

        if ($this->source) {
            $metadata['source'] = $this->source->toArray();
        }

        if ($this->dist) {
            $metadata['dist'] = $this->dist->toArray();
        }

        if ($this->time) {
            $metadata['time'] = $this->time;
        }

        // Composer's cooldown relies on it, so one that the author put in
        // composer.json must never get through.
        unset($metadata['published-time']);

        if ($this->publishedTime) {
            $metadata['published-time'] = $this->publishedTime;
        }

        return $metadata;
    }
}
