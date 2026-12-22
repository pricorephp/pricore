<?php

use App\Domains\Activity\Actions\RecordActivityTask;
use App\Domains\Mirror\Jobs\CompleteMirrorSyncBatchJob;
use App\Domains\Organization\Contracts\Enums\OrganizationRole;
use App\Domains\Repository\Actions\CleanupGitCloneAction;
use App\Domains\Repository\Contracts\Enums\SyncStatus;
use App\Domains\Repository\Jobs\CompleteSyncBatchJob;
use App\Domains\Security\Actions\MatchAdvisoriesForPackageAction;
use App\Domains\Security\Jobs\ScanPackageVersionsJob;
use App\Domains\Security\Jobs\SendVulnerabilityNotificationJob;
use App\Models\Mirror;
use App\Models\Organization;
use App\Models\Package;
use App\Models\PackageVersion;
use App\Models\Repository;
use App\Models\RepositorySyncLog;
use App\Models\SecurityAdvisory;
use App\Models\SecurityAdvisoryMatch;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->organization = Organization::factory()->create();
    $this->package = Package::factory()->withoutRepository()->forOrganization($this->organization)->create(['name' => 'vendor/demo']);
    $this->scan = app(MatchAdvisoriesForPackageAction::class);
});

it('queues only the packages with unscanned revisions after a batch and skips disabled organizations', function (bool $mirror, bool $enabled) {
    $this->organization->update(['security_audits_enabled' => $enabled]);
    $source = $mirror ? Mirror::factory()->forOrganization($this->organization)->create()
        : Repository::factory()->forOrganization($this->organization)->create();
    $key = $mirror ? 'mirror_uuid' : 'repository_uuid';
    $this->package->update([$key => $source->uuid]);
    $old = Package::factory()->withoutRepository()->forOrganization($this->organization)->create([$key => $source->uuid]);
    PackageVersion::factory()->forPackage($old)->create();
    $this->scan->handle($old);
    PackageVersion::factory()->forPackage($this->package)->create();
    PackageVersion::factory()->forPackage($this->package)->devBranch()->create();

    Queue::fake([ScanPackageVersionsJob::class]);
    $batch = Bus::batch([])->dispatch();
    Cache::put("sync-batch:{$batch->id}:added", 2);
    if ($mirror) {
        $log = $source->syncLogs()->create(['started_at' => now(), 'status' => SyncStatus::Pending]);
        (new CompleteMirrorSyncBatchJob($log->uuid, $source->uuid, $batch->id))->handle(app(RecordActivityTask::class));
    } else {
        $log = RepositorySyncLog::factory()->for($source)->pending()->create();
        (new CompleteSyncBatchJob($log->uuid, $source->uuid, null, $batch->id))
            ->handle(app(CleanupGitCloneAction::class), app(RecordActivityTask::class));
    }

    if (! $enabled) {
        Queue::assertNotPushed(ScanPackageVersionsJob::class);
        expect($this->package->versions()->whereNotNull('pending_scan_uuid')->count())->toBe(2);

        return;
    }

    Queue::assertPushed(ScanPackageVersionsJob::class, 1);
    Queue::assertPushed(ScanPackageVersionsJob::class, fn ($job) => $job->package->is($this->package) && $job->pendingOnly);
})->with([false, true])->with([false, true]);

it('reserves unchanged versions for full scans and ignores changes to dist metadata', function () {
    $old = PackageVersion::factory()->forPackage($this->package)->create(['version' => '1.0.0', 'normalized_version' => '1.0.0.0']);
    $new = PackageVersion::factory()->forPackage($this->package)->create(['version' => '2.0.0', 'normalized_version' => '2.0.0.0']);
    $this->scan->handle($this->package);
    $this->travel(1)->minute();
    $old->refresh()->update(['dist_path' => 'new.zip', 'readme' => '# New readme']);
    $new->refresh()->update(['source_reference' => str_repeat('a', 40)]);
    $modified = $new->updated_at;
    expect($old->refresh()->pending_scan_uuid)->toBeNull()->and($new->pending_scan_uuid)->not->toBeNull();
    $this->travel(1)->minute();

    SecurityAdvisory::factory()->forPackage('vendor/demo')->affectedVersions('*')->create();
    Queue::fake([SendVulnerabilityNotificationJob::class]);
    ScanPackageVersionsJob::dispatchSync($this->package, true);
    Queue::assertPushed(SendVulnerabilityNotificationJob::class, 1);

    expect($new->refresh()->pending_scan_uuid)->toBeNull()
        ->and($new->updated_at->equalTo($modified))->toBeTrue()
        ->and($new->advisoryMatches()->count())->toBe(1)
        ->and($old->advisoryMatches()->count())->toBe(0);
    ScanPackageVersionsJob::dispatchSync($this->package);
    expect($old->advisoryMatches()->count())->toBe(1);
    Queue::assertPushed(SendVulnerabilityNotificationJob::class, 1);
});

it('retains the pending marker if the version changes during a scan', function () {
    $version = PackageVersion::factory()->forPackage($this->package)->create();
    $token = $version->pending_scan_uuid;
    $changed = false;
    DB::listen(function (QueryExecuted $event) use (&$changed, $version) {
        if (! $changed && str_contains($event->sql, 'security_advisories')) {
            $changed = true;
            $version->update(['composer_json' => ['require' => ['test/changed' => '^1.0']]]);
        }
    });

    $this->scan->handle($this->package, pendingOnly: true);
    expect($version->refresh()->pending_scan_uuid)->not->toBeNull()->not->toBe($token);

    $this->scan->handle($this->package, pendingOnly: true);
    expect($version->refresh()->pending_scan_uuid)->toBeNull();
});

it('rolls back the matches and leaves the marker pending when a scan fails', function () {
    $version = PackageVersion::factory()->forPackage($this->package)->create();
    SecurityAdvisory::factory()->forPackage($this->package->name)->affectedVersions('*')->create();
    DB::listen(function (QueryExecuted $event) {
        if (str_starts_with($event->sql, 'insert') && str_contains($event->sql, 'security_advisory_matches')) {
            throw new RuntimeException('Scan interrupted');
        }
    });

    expect(fn () => $this->scan->handle($this->package, pendingOnly: true))->toThrow(RuntimeException::class, 'Scan interrupted');
    expect($version->refresh()->pending_scan_uuid)->not->toBeNull()
        ->and($version->advisoryMatches()->count())->toBe(0);
});

it('batches matches and preserves existing notifications when a dependency is removed', function () {
    foreach (range(1, 101) as $n) {
        PackageVersion::factory()->forPackage($this->package)->create([
            'version' => "1.0.$n",
            'normalized_version' => "1.0.$n.0",
            'composer_json' => ['require-dev' => ['vendor/dep' => '^2']],
            'readme' => str_repeat('x', 8192),
        ]);
    }

    SecurityAdvisory::factory()->forPackage('vendor/demo')->affectedVersions('*')->create();
    SecurityAdvisory::factory()->forPackage('vendor/dep')->affectedVersions('>=2')->create();
    DB::enableQueryLog();
    $counts = $this->scan->handle($this->package, pendingOnly: true);
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();
    expect($counts)->toHaveCount(101)
        ->and(array_sum($counts))->toBe(202)
        ->and($queries->filter(fn ($sql) => str_contains($sql, 'security_advisories')))->toHaveCount(2)
        ->and($queries->first())->not->toContain('readme')->not->toContain('*')
        ->and($queries->count())->toBeLessThan(15);

    $version = $this->package->versions()->firstOrFail();
    $direct = $version->advisoryMatches()->whereNull('dependency_name')->sole();
    $direct->update(['notified_at' => now()]);
    $version->update(['composer_json' => []]);
    expect($this->scan->handle($this->package, pendingOnly: true))->toBe([])
        ->and(SecurityAdvisoryMatch::count())->toBe(201)
        ->and($version->advisoryMatches()->sole()->uuid)->toBe($direct->uuid)
        ->and($direct->refresh()->notified_at)->not->toBeNull();
});

it('locks versions by primary key only, so scans do not deadlock with syncs on MySQL', function (bool $pendingOnly) {
    PackageVersion::factory()->forPackage($this->package)->create();

    DB::enableQueryLog();
    $this->scan->handle($this->package, $pendingOnly);
    $locking = collect(DB::getQueryLog())->pluck('query')
        ->filter(fn ($sql) => str_starts_with($sql, 'select') && str_contains($sql, 'composer_json'));
    DB::disableQueryLog();

    expect($locking)->toHaveCount(1)
        ->and(str($locking->first())->after(' where ')->toString())
        ->toContain('uuid')->not->toContain('package_uuid')->not->toContain('pending_scan_uuid');
})->with([false, true]);

it('requests a full scan only when audits are re-enabled', function () {
    $owner = $this->organization->owner;
    joinOrganization($this->organization, $owner, OrganizationRole::Owner);
    $this->organization->update(['security_audits_enabled' => false]);
    Bus::fake();
    $settings = ['security_audits_enabled' => true, 'security_notifications_enabled' => false];
    $url = "/organizations/{$this->organization->slug}/settings/security";
    $this->actingAs($owner)->patch($url, $settings)->assertRedirect();
    $this->actingAs($owner)->patch($url, $settings)->assertRedirect();

    Bus::assertBatchCount(1);
    Bus::assertBatched(fn ($batch) => $batch->jobs->count() === 1 && ! $batch->jobs->first()->pendingOnly);
});

it('retains mixed-case direct and dependency matches across incremental and full scans', function () {
    $this->package->update(['name' => 'Vendor/Demo']);
    $version = PackageVersion::factory()->forPackage($this->package)->create([
        'normalized_version' => '1.0.0.0',
        'composer_json' => ['require' => ['Acme/Lib' => '^1.0']],
    ]);
    SecurityAdvisory::factory()->forPackage('vendor/demo')->affectedVersions('*')->create();
    SecurityAdvisory::factory()->forPackage('ACME/lib')->affectedVersions('<1.1')->create();

    expect($this->scan->handle($this->package, true))->toBe([$version->uuid => 2]);
    $ids = $version->advisoryMatches()->pluck('uuid')->all();
    expect($this->scan->handle($this->package))->toBe([])
        ->and($version->advisoryMatches()->pluck('uuid')->all())->toEqualCanonicalizing($ids)
        ->and($version->advisoryMatches()->whereNotNull('dependency_name')->value('dependency_name'))->toBe('Acme/Lib');
});

it('keeps a notified dependency match when only its capitalization changes', function () {
    $version = PackageVersion::factory()->forPackage($this->package)->create([
        'composer_json' => ['require' => ['acme/lib' => '^1.0']],
    ]);
    SecurityAdvisory::factory()->forPackage('acme/lib')->affectedVersions('<1.1')->create();

    expect($this->scan->handle($this->package))->toBe([$version->uuid => 1]);
    $original = $version->advisoryMatches()->sole();
    $original->update(['notified_at' => now()->startOfSecond()]);
    $version->update(['composer_json' => ['require' => ['Acme/Lib' => '^1.0']]]);

    expect($this->scan->handle($this->package, true))->toBe([])
        ->and($version->advisoryMatches()->sole()->uuid)->toBe($original->uuid)
        ->and($original->fresh()->notified_at->equalTo($original->notified_at))->toBeTrue();
});

it('counts one dependency once across differently cased requirements', function () {
    $version = PackageVersion::factory()->forPackage($this->package)->create([
        'composer_json' => ['require' => ['acme/lib' => '^1.0'], 'require-dev' => ['Acme/Lib' => '^1.0']],
    ]);
    SecurityAdvisory::factory()->forPackage('acme/lib')->affectedVersions('<1.1')->create();

    expect($this->scan->handle($this->package))->toBe([$version->uuid => 1])
        ->and($version->advisoryMatches()->count())->toBe(1)
        ->and($this->scan->handle($this->package))->toBe([]);
});
