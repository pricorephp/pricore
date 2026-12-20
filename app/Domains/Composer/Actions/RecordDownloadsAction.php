<?php

namespace App\Domains\Composer\Actions;

use App\Domains\Composer\Contracts\Data\DownloadNotificationData;
use App\Models\Organization;
use App\Models\PackageDownload;
use Illuminate\Support\Str;

class RecordDownloadsAction
{
    /**
     * Record download notifications for an organization.
     *
     * @param  array<int, DownloadNotificationData>  $downloads
     * @param  bool  $knownPackagesOnly  Skip names that are not packages of the organization, for callers without a token
     * @return int Number of recorded downloads
     */
    public function handle(Organization $organization, array $downloads, bool $knownPackagesOnly = false): int
    {
        $packageNames = collect($downloads)->pluck('name')->unique()->all();

        $packageUuids = $organization->packages()
            ->whereIn('name', $packageNames)
            ->pluck('uuid', 'name');

        $now = now();

        $records = collect($downloads)
            ->when($knownPackagesOnly, fn ($downloads) => $downloads->filter(
                fn (DownloadNotificationData $download) => $packageUuids->has($download->name),
            ))
            ->map(fn (DownloadNotificationData $download) => [
                'uuid' => (string) Str::uuid(),
                'organization_uuid' => $organization->uuid,
                'package_uuid' => $packageUuids->get($download->name),
                'package_name' => $download->name,
                'version' => $download->version,
                'downloaded_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ])->values()->all();

        if ($records !== []) {
            PackageDownload::insert($records);
        }

        return count($records);
    }
}
