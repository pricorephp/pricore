<?php

use App\Domains\Repository\Actions\ClaimSharedVersionsAction;
use App\Domains\Repository\Actions\CollectRefsAction;
use App\Domains\Repository\Actions\CreateGitCloneAction;
use App\Domains\Repository\Actions\CreateSyncLogAction;
use App\Domains\Repository\Actions\FilterChangedRefsAction;
use App\Domains\Repository\Actions\PruneEmptyRefsAction;
use App\Domains\Repository\Actions\RemoveStaleVersionsAction;
use App\Domains\Repository\Jobs\SyncRepositoryJob;
use App\Models\Organization;
use App\Models\Package;
use App\Models\PackageVersion;
use App\Models\Repository;
use App\Models\User;
use App\Models\UserGitCredential;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->requestWhileListingRefs = false;
    $this->accessLost = false;

    Http::fake([
        'api.github.com/repos/*/tags*' => function (Request $request) {
            // A push arriving after the refs were listed, while the job still runs
            if ($this->requestWhileListingRefs) {
                $this->repository->newQuery()->whereKey($this->repository->uuid)->update(['sync_requested_at' => now()]);
            }

            return Http::response([['name' => 'v1.0.0', 'commit' => ['sha' => 'abc123']]]);
        },
        'api.github.com/repos/*/branches*' => Http::response([]),
        'api.github.com/repos/*' => fn () => $this->accessLost
            ? Http::response(['message' => 'Not Found'], 404)
            : Http::response(['name' => 'test-repo', 'full_name' => 'owner/test-repo']),
    ]);

    $user = User::factory()->create();
    $organization = Organization::factory()->create();
    $this->repository = Repository::factory()
        ->for($organization, 'organization')
        ->github()
        ->create(['credential_user_uuid' => $user->uuid]);

    UserGitCredential::factory()->for($user, 'user')->github()->create();

    $this->package = Package::factory()->forOrganization($organization)->forRepository($this->repository)->create();

    $this->runJob = function (SyncRepositoryJob $job): SyncRepositoryJob {
        $job->handle(
            app(CreateSyncLogAction::class),
            app(CollectRefsAction::class),
            app(ClaimSharedVersionsAction::class),
            app(CreateGitCloneAction::class),
            app(FilterChangedRefsAction::class),
            app(RemoveStaleVersionsAction::class),
            app(PruneEmptyRefsAction::class),
        );

        return $job;
    };

    $this->syncUpToDate = fn () => PackageVersion::factory()->forPackage($this->package)->create([
        'version' => 'v1.0.0',
        'source_reference' => 'abc123',
    ]);
});

it('clears a request made before the refs were listed', function () {
    ($this->syncUpToDate)();
    $this->repository->update(['sync_requested_at' => now()]);

    $job = ($this->runJob)((new SyncRepositoryJob($this->repository))->withFakeQueueInteractions());

    $job->assertNotReleased();
    expect($this->repository->fresh()?->sync_requested_at)->toBeNull();
});

it('runs again for a request made after the refs were listed', function () {
    ($this->syncUpToDate)();
    $this->repository->update(['sync_requested_at' => now()]);
    $this->requestWhileListingRefs = true;

    $job = ($this->runJob)((new SyncRepositoryJob($this->repository))->withFakeQueueInteractions());

    $job->assertReleased();
    expect($this->repository->fresh()?->sync_requested_at)->not->toBeNull();
});

it('keeps a full sync requested while it ran for the next sync', function () {
    ($this->syncUpToDate)();
    $this->repository->update(['full_sync_requested_at' => now()->subMinute()]);

    Http::fake([
        'api.github.com/repos/*/branches*' => function () {
            $this->repository->newQuery()->whereKey($this->repository->uuid)->update(['full_sync_requested_at' => now()]);

            return Http::response([]);
        },
    ]);

    Bus::fake();

    $job = ($this->runJob)((new SyncRepositoryJob($this->repository))->withFakeQueueInteractions());

    // The earlier full sync request was honoured: the unchanged ref was synced
    Bus::assertBatched(fn ($batch) => $batch->jobs->count() === 1);
    expect($this->repository->fresh()?->full_sync_requested_at)->not->toBeNull();
    $job->assertNotReleased();
});

it('leaves a request made while the refs were listed to the batch completion', function () {
    Bus::fake();
    $this->requestWhileListingRefs = true;

    $job = ($this->runJob)((new SyncRepositoryJob($this->repository))->withFakeQueueInteractions());

    Bus::assertBatched(fn ($batch) => $batch->jobs->count() === 1);
    $job->assertNotReleased();
    expect($this->repository->fresh()?->sync_requested_at)->not->toBeNull();
});

it('does not run again when run outside the queue', function () {
    ($this->syncUpToDate)();
    $this->requestWhileListingRefs = true;

    ($this->runJob)(new SyncRepositoryJob($this->repository));

    expect($this->repository->fresh()?->sync_requested_at)->not->toBeNull();
});

it('keeps a full sync request when the sync fails', function () {
    $this->accessLost = true;
    $this->repository->update(['full_sync_requested_at' => now()]);

    expect(fn () => ($this->runJob)(new SyncRepositoryJob($this->repository)))->toThrow(Throwable::class);

    expect($this->repository->fresh()?->full_sync_requested_at)->not->toBeNull();
});
