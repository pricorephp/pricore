<?php

namespace App\Http\Controllers\Composer;

use App\Domains\Composer\Actions\ResolvePackagesJsonLastModifiedAction;
use App\Domains\Mirror\Contracts\Enums\MirrorSyncMode;
use App\Domains\Package\Contracts\Interfaces\PackageAccessResolverInterface;
use App\Http\Controllers\Controller;
use App\Models\AccessToken;
use App\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PackageController extends Controller
{
    public function index(
        Request $request,
        Organization $organization,
        ResolvePackagesJsonLastModifiedAction $resolvePackagesJsonLastModifiedAction,
        PackageAccessResolverInterface $packageAccessResolver,
    ): JsonResponse {
        $accessToken = $request->attributes->get('accessToken');

        $baseUrl = url("/{$organization->slug}/p2");
        $notifyBatchUrl = url("/{$organization->slug}/notify-batch");

        $rootMetadata = [
            'metadata-url' => "{$baseUrl}/%package%.json",
            'notify-batch' => $notifyBatchUrl,
            'security-advisories' => [
                'api-url' => route('composer.security-advisories', ['organization' => $organization->slug]),
                'metadata' => false,
            ],
        ];

        // Composer blocks what is on the list by default, so an organization
        // that turned blocking off must not advertise it. Only packages from
        // another registry can be on it.
        if ($organization->malware_blocking_enabled && $organization->mirrors()->exists()) {
            $rootMetadata['filter'] = [
                'metadata' => true,
                'lists' => ['malware' => ['enabled' => true]],
                'summary-url' => route('composer.malware-summary', ['organization' => $organization->slug]),
            ];
        }

        // With on-demand imports Composer must be able to ask for unlisted packages.
        if (! MirrorSyncMode::onDemandEnabled() || ! $organization->mirrors()->where('sync_mode', MirrorSyncMode::OnDemand)->exists()) {
            $rootMetadata['available-packages'] = $packageAccessResolver
                ->visiblePackagesQuery($accessToken instanceof AccessToken ? $accessToken : null, $organization)
                ->pluck('name')
                ->sort()
                ->values()
                ->all();
        }

        $response = response()->json($rootMetadata);
        $bodyHash = md5((string) $response->getContent());

        $response->setLastModified($resolvePackagesJsonLastModifiedAction->handle($organization, $bodyHash))
            ->setEtag($bodyHash)
            ->setPrivate()
            ->setMaxAge(300);

        if ($this->isNotModified($request, $response)) {
            $response->setNotModified();
        }

        return $response;
    }

    /**
     * Unlike Response::isNotModified(), If-Modified-Since must match exactly:
     * an earlier or later date belongs to a different body.
     */
    private function isNotModified(Request $request, JsonResponse $response): bool
    {
        $ifNoneMatch = $request->getETags();

        if ($ifNoneMatch !== []) {
            return in_array('*', $ifNoneMatch, true)
                || in_array($response->getEtag(), $ifNoneMatch, true)
                || in_array('W/'.$response->getEtag(), $ifNoneMatch, true);
        }

        $ifModifiedSince = $request->headers->get('If-Modified-Since');

        return $ifModifiedSince !== null
            && strtotime($ifModifiedSince) === $response->getLastModified()?->getTimestamp();
    }
}
