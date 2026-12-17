<?php

namespace App\Domains\Mirror\Services\RegistryClient;

use App\Domains\Repository\Contracts\Data\ComposerMetadataData;
use App\Domains\Repository\Contracts\Data\DistArchiveData;
use Illuminate\Support\Facades\Log;

/**
 * Package names and versions from an upstream registry become parts of
 * dist archive paths, and anyone can point a mirror at a registry
 * they control. Entries that could not be stored safely are left out.
 * References are made safe when sync stores them.
 */
class UpstreamMetadataFilter
{
    public static function isSafePackageName(mixed $packageName): bool
    {
        return is_string($packageName) && ComposerMetadataData::isPathSafeName($packageName);
    }

    /**
     * @param  array<int, mixed>  $packageNames
     * @return array<int, string>
     */
    public static function packageNames(array $packageNames): array
    {
        return array_values(array_filter($packageNames, static::isSafePackageName(...)));
    }

    /**
     * @param  array<int|string, mixed>  $versions  version => composer.json data
     * @return array<string, array<string, mixed>>
     */
    public static function versions(string $packageName, array $versions): array
    {
        $safeVersions = [];

        foreach ($versions as $version => $composerJson) {
            $version = (string) $version;

            if (is_array($composerJson) && DistArchiveData::isPathSafeVersion($version)) {
                $safeVersions[$version] = $composerJson;

                continue;
            }

            Log::warning('Skipped mirror version with unsafe metadata', [
                'package' => $packageName,
                'version' => $version,
            ]);
        }

        return $safeVersions;
    }
}
