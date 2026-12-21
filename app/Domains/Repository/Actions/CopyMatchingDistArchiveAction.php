<?php

namespace App\Domains\Repository\Actions;

use App\Domains\Repository\Contracts\Data\DistArchiveData;
use App\Models\PackageVersion;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use League\Flysystem\FilesystemException;

class CopyMatchingDistArchiveAction
{
    /**
     * A tag and a branch can point at exactly the same tree. Verify the bytes
     * before reusing them and give each version its own file for retention.
     * Returns the verified checksum or null to download from Git as usual.
     */
    public function handle(PackageVersion $version, string $organizationSlug, string $tempPath): ?string
    {
        $reference = $version->source_reference;

        if (! $reference || ! preg_match('/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/', $reference) || ! $version->source_url) {
            return null;
        }

        $candidate = PackageVersion::query()
            ->where('package_uuid', $version->package_uuid)
            ->where('source_reference', $reference)
            ->where('source_path', $version->source_path)
            ->where('source_url', $version->source_url)
            ->whereKeyNot($version->uuid)
            ->whereNotNull('dist_path')
            ->whereNotNull('dist_shasum')
            ->whereNotNull('dist_size')
            ->first(['version', 'source_path', 'source_url', 'source_reference', 'dist_path', 'dist_shasum', 'dist_size']);

        // Git paths are case sensitive even on databases with a case-insensitive collation.
        if (! $candidate || $candidate->source_path !== $version->source_path
            || $candidate->source_url !== $version->source_url || $candidate->source_reference !== $reference) {
            return null;
        }

        try {
            $path = DistArchiveData::pathFor($organizationSlug, $version->package->name, $candidate->version, $reference);
            if ($candidate->dist_path !== $path) {
                return null;
            }

            $stream = Storage::disk(config('pricore.dist.disk'))->readStream($path);
            if (! is_resource($stream)) {
                return null;
            }

            try {
                if (file_put_contents($tempPath, $stream) === $candidate->dist_size
                    && sha1_file($tempPath) === $candidate->dist_shasum) {
                    return $candidate->dist_shasum;
                }
            } finally {
                fclose($stream);
            }

            if (file_exists($tempPath)) {
                unlink($tempPath);
            }
        } catch (FilesystemException|InvalidArgumentException) {
            // A concurrent retention pass or a legacy path can make this a miss.
            return null;
        }

        return null;
    }
}
