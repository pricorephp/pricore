<?php

use App\Domains\Repository\Contracts\Enums\RepositorySyncStatus;
use App\Domains\Repository\Exceptions\GitProviderRateLimitedException;
use App\Domains\Repository\Jobs\Middleware\ReleaseWhenRateLimited;
use App\Domains\Repository\Jobs\SyncRepositoryJob;
use App\Models\Organization;
use App\Models\Repository;
use App\Models\User;
use App\Models\UserGitCredential;
use Illuminate\Contracts\Queue\Job;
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

    expect($middleware)->toHaveCount(1)
        ->and($middleware[0])->toBeInstanceOf(ReleaseWhenRateLimited::class);

    $middleware[0]->handle($syncRepositoryJob, fn (SyncRepositoryJob $job) => app()->call([$job, 'handle']));

    expect($this->repository->refresh()->sync_status)->toBe(RepositorySyncStatus::Ok)
        ->and($this->repository->syncLogs()->count())->toBe(0)
        ->and(Cache::get("git-provider-rate-limit:{$this->repository->uuid}"))->toBe(now()->getTimestamp() + 120);
});

it('fails a sync run inline when rate limited', function () {
    expect(fn () => SyncRepositoryJob::dispatchSync($this->repository))
        ->toThrow(GitProviderRateLimitedException::class);

    expect($this->repository->refresh()->sync_status)->toBe(RepositorySyncStatus::Failed)
        ->and($this->repository->syncLogs()->count())->toBe(1);
});
