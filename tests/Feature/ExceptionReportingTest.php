<?php

use App\Domains\Mirror\Exceptions\MirrorSyncException;
use App\Domains\Repository\Exceptions\GitProviderException;
use App\Domains\Repository\Exceptions\GitProviderRateLimitedException;
use Illuminate\Contracts\Debug\ExceptionHandler;
use League\OAuth2\Server\Exception\OAuthServerException;

it('does not report failures the user has to resolve', function (Throwable $exception) {
    expect(app(ExceptionHandler::class)->shouldReport($exception))->toBeFalse();
})->with([
    'rejected git credentials' => fn () => new GitProviderException('GitHub rejected the token (HTTP 401).'),
    'git provider rate limit' => fn () => new GitProviderRateLimitedException(60),
    'unsupported mirror registry' => fn () => new MirrorSyncException('Unsupported registry format'),
    'expired OAuth token' => fn () => OAuthServerException::accessDenied('Access token could not be verified'),
]);

it('still reports OAuth server failures', function () {
    expect(app(ExceptionHandler::class)->shouldReport(OAuthServerException::serverError('Signing key missing')))->toBeTrue();
});

it('keeps retry_after above the longest job timeout', function (string $connection) {
    expect(config("queue.connections.{$connection}.retry_after"))->toBeGreaterThan(300);
})->with(['database', 'redis']);
