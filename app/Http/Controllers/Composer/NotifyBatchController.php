<?php

namespace App\Http\Controllers\Composer;

use App\Domains\Composer\Actions\RecordDownloadsAction;
use App\Domains\Composer\Contracts\Data\DownloadNotificationData;
use App\Domains\Composer\Requests\NotifyBatchRequest;
use App\Http\Controllers\Controller;
use App\Models\AccessToken;
use App\Models\Organization;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;

class NotifyBatchController extends Controller
{
    private const int ANONYMOUS_NOTIFICATIONS_PER_MINUTE = 60;

    public function __invoke(
        NotifyBatchRequest $request,
        Organization $organization,
        RecordDownloadsAction $recordDownloads,
    ): Response {
        $isAnonymous = ! $request->attributes->get('accessToken') instanceof AccessToken;

        // Limited here rather than with throttle middleware, which runs before
        // the token is resolved
        if ($isAnonymous) {
            $rateLimiterKey = "composer-notify:{$organization->uuid}:{$request->ip()}";

            if (RateLimiter::tooManyAttempts($rateLimiterKey, self::ANONYMOUS_NOTIFICATIONS_PER_MINUTE)) {
                throw new ThrottleRequestsException('Too many download notifications.', headers: [
                    'Retry-After' => RateLimiter::availableIn($rateLimiterKey),
                ]);
            }

            RateLimiter::hit($rateLimiterKey);
        }

        /** @var array<int, array{name: string, version: string}> $validated */
        $validated = $request->validated('downloads');

        $downloads = collect($validated)
            ->map(fn (array $item) => new DownloadNotificationData(
                name: $item['name'],
                version: $item['version'],
            ))
            ->all();

        $recordDownloads->handle(
            organization: $organization,
            downloads: $downloads,
            knownPackagesOnly: $isAnonymous,
        );

        return response()->noContent();
    }
}
