<?php

use App\Domains\Repository\Contracts\Enums\RepositorySyncStatus;
use App\Domains\Repository\Contracts\Enums\SyncStatus;
use App\Domains\Repository\Exceptions\GitProviderRateLimitedException;
use App\Domains\Repository\Jobs\Middleware\ReleaseWhenRateLimited;
use App\Domains\Repository\Jobs\SyncRepositoryJob;
use App\Models\Organization;
use App\Models\Repository;
use App\Models\User;
use App\Models\UserGitCredential;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();
    Http::fake(['api.github.com/*' => Http::response([], 429, ['Retry-After' => '120'])]);

    $user = User::factory()->create();
    $credential = UserGitCredential::factory()->for($user, 'user')->github()->create();

    $this->repository = Repository::factory()
        ->for(Organization::factory()->create(['owner_uuid' => $user->uuid]), 'organization')
        ->github()
        ->create([
            'credential_user_uuid' => $user->uuid,
            'git_credential_uuid' => $credential->uuid,
            'repo_identifier' => 'acme/package',
            'sync_status' => RepositorySyncStatus::Ok,
        ]);
});

it('waits out a rate limit on the queue instead of failing the sync', function () {
    $this->freezeSecond();

    $queueJob = Mockery::mock(Job::class);
    $queueJob->shouldReceive('release')->once()->with(120);

    $syncRepositoryJob = new SyncRepositoryJob($this->repository);
    $syncRepositoryJob->setJob($queueJob);

    $middleware = $syncRepositoryJob->middleware();

    expect($middleware)->toHaveCount(2)
        ->and($middleware[0])->toBeInstanceOf(WithoutOverlapping::class)
        ->and($middleware[1])->toBeInstanceOf(ReleaseWhenRateLimited::class);

    $middleware[1]->handle($syncRepositoryJob, fn (SyncRepositoryJob $job) => app()->call([$job, 'handle']));

    expect($this->repository->refresh()->sync_status)->toBe(RepositorySyncStatus::Ok)
        ->and($this->repository->syncLogs()->count())->toBe(0)
        ->and(Cache::get("git-provider-rate-limit:{$this->repository->git_credential_uuid}"))->toBe(now()->getTimestamp() + 120);
});

it('fails a sync run inline when rate limited', function () {
    expect(fn () => SyncRepositoryJob::dispatchSync($this->repository))
        ->toThrow(GitProviderRateLimitedException::class);

    expect($this->repository->refresh()->sync_status)->toBe(RepositorySyncStatus::Failed)
        ->and($this->repository->syncLogs()->count())->toBe(1);
});

it('releases a sync while another one for the repository runs', function () {
    $queueJob = Mockery::mock(Job::class);
    $queueJob->shouldReceive('release')->once()->with(30);

    $syncRepositoryJob = new SyncRepositoryJob($this->repository);
    $syncRepositoryJob->setJob($queueJob);

    $withoutOverlapping = $syncRepositoryJob->middleware()[0];
    $ran = false;

    Cache::lock($withoutOverlapping->getLockKey($syncRepositoryJob), 60)->get();

    $withoutOverlapping->handle($syncRepositoryJob, function () use (&$ran) {
        $ran = true;
    });

    expect($ran)->toBeFalse();
});

it('records the failure when the worker gives up on a waiting sync', function () {
    $this->repository->update(['sync_status' => RepositorySyncStatus::Pending]);

    (new SyncRepositoryJob($this->repository))->failed(new MaxAttemptsExceededException('attempted too many times'));

    expect($this->repository->refresh()->sync_status)->toBe(RepositorySyncStatus::Failed)
        ->and($this->repository->syncLogs()->sole()->error_message)->toContain('rate limit did not reset in time');
});

it('leaves a failure already recorded by the sync as it is', function () {
    (new SyncRepositoryJob($this->repository))->failed(new RuntimeException('boom'));

    expect($this->repository->syncLogs()->count())->toBe(0);
});

it('leaves the outcome of a newer sync alone when an older waiting one expires', function () {
    $queueJob = Mockery::mock(Job::class);
    $queueJob->shouldReceive('payload')->andReturn(['createdAt' => now()->subHours(6)->getTimestamp()]);

    $this->repository->syncLogs()->create(['status' => SyncStatus::Success, 'started_at' => now()->subHour()]);

    $syncRepositoryJob = new SyncRepositoryJob($this->repository);
    $syncRepositoryJob->setJob($queueJob);
    $syncRepositoryJob->failed(new MaxAttemptsExceededException('attempted too many times'));

    expect($this->repository->refresh()->sync_status)->toBe(RepositorySyncStatus::Ok)
        ->and($this->repository->syncLogs()->sole()->status)->toBe(SyncStatus::Success);
});

it('fails the log of a sync that timed out', function () {
    $syncLog = $this->repository->syncLogs()->create(['status' => SyncStatus::Pending, 'started_at' => now()]);

    (new SyncRepositoryJob($this->repository))->failed(new TimeoutExceededException('timed out'));

    expect($syncLog->refresh()->status)->toBe(SyncStatus::Failed)
        ->and($syncLog->error_message)->toBe('The sync timed out.')
        ->and($this->repository->refresh()->sync_status)->toBe(RepositorySyncStatus::Failed);
});
