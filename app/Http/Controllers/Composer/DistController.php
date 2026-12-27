<?php

namespace App\Http\Controllers\Composer;

use App\Domains\Composer\Actions\RequestDistArchiveRebuildAction;
use App\Domains\Composer\Actions\ResolveDistArchiveAction;
use App\Domains\Mirror\Actions\FetchMirrorDistOnDemandAction;
use App\Domains\Mirror\Exceptions\MirrorDistDownloadException;
use App\Domains\Package\Contracts\Interfaces\PackageAccessResolverInterface;
use App\Http\Controllers\Controller;
use App\Models\AccessToken;
use App\Models\MalwareListing;
use App\Models\Organization;
use App\Models\Package;
use Composer\Semver\VersionParser;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnexpectedValueException;

class DistController extends Controller
{
    public function download(
        Request $request,
        Organization $organization,
        string $vendor,
        string $package,
        string $version,
        string $reference,
        ResolveDistArchiveAction $resolveDistArchiveAction,
        RequestDistArchiveRebuildAction $requestDistArchiveRebuildAction,
        FetchMirrorDistOnDemandAction $fetchMirrorDistOnDemandAction,
        PackageAccessResolverInterface $packageAccessResolver,
    ): Response {
        $accessToken = $request->attributes->get('accessToken');

        $visiblePackage = $packageAccessResolver
            ->visiblePackagesQuery($accessToken instanceof AccessToken ? $accessToken : null, $organization)
            ->where('name', "{$vendor}/{$package}")
            ->first();

        if (! $visiblePackage) {
            return $this->notFound();
        }

        if ($organization->malware_blocking_enabled && $this->isMalware($visiblePackage, $version)) {
            $message = "{$visiblePackage->name} {$version} is blocked because it is listed as malware.";

            return response()->json(['error' => $message, 'warning' => $message], 410);
        }

        $distPath = $resolveDistArchiveAction->handle(
            organization: $organization,
            package: $visiblePackage,
            version: $version,
            reference: $reference,
        );

        if (! $distPath && $requestDistArchiveRebuildAction->handle($visiblePackage, $version, $reference)) {
            // Composer 2.11+ retries a 503 up to three times, waiting as long as
            // Retry-After asks (60 seconds at most), before falling back to source.
            // Older versions retry within a second, so they fall back at once.
            return response()->json(['error' => 'The archive is being built, retry shortly'], 503, [
                'Retry-After' => '60',
                'Cache-Control' => 'no-store',
            ]);
        }

        if (! $distPath) {
            try {
                $distPath = $fetchMirrorDistOnDemandAction->handle(
                    organization: $organization,
                    package: $visiblePackage,
                    version: $version,
                    reference: $reference,
                );
            } catch (MirrorDistDownloadException) {
                return response()->json(['error' => 'The archive could not be downloaded from the upstream registry'], 502);
            } catch (LockTimeoutException) {
                return response()->json(['error' => 'The archive is still being downloaded, try again shortly'], 503);
            }
        }

        if (! $distPath) {
            return $this->notFound();
        }

        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk(config('pricore.dist.disk'));

        /** @var string $diskName */
        $diskName = config('pricore.dist.disk');

        /** @var array{driver?: string} $diskConfig */
        $diskConfig = config("filesystems.disks.{$diskName}", []);

        if (($diskConfig['driver'] ?? 'local') === 's3') {
            /** @var int $expiry */
            $expiry = config('pricore.dist.signed_url_expiry', 30);

            $url = $disk->temporaryUrl($distPath, now()->addMinutes($expiry));

            return redirect($url)->header('Cache-Control', 'private, no-store');
        }

        /** @var StreamedResponse $response */
        $response = $disk->download($distPath);

        $response->headers->set('Cache-Control', 'private, max-age=31536000, immutable');
        $response->headers->set('ETag', '"'.$reference.'"');

        return $response;
    }

    protected function isMalware(Package $package, string $version): bool
    {
        $malwareListing = MalwareListing::forPackage($package);

        if (! $malwareListing) {
            return false;
        }

        try {
            return $malwareListing->affects((new VersionParser)->normalize($version));
        } catch (UnexpectedValueException) {
            return false;
        }
    }

    protected function notFound(): Response
    {
        return response()->json(['error' => 'Not found'], 404);
    }
}
