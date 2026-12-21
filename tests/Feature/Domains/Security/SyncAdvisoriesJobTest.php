<?php

use App\Domains\Security\Actions\FetchAdvisoriesAction;
use App\Domains\Security\Exceptions\AdvisorySyncException;
use App\Domains\Security\Jobs\ScanPackageVersionsJob;
use App\Domains\Security\Jobs\SyncAdvisoriesJob;
use App\Models\AdvisorySyncMetadata;
use App\Models\Organization;
use App\Models\Package;
use App\Models\PackageVersion;
use App\Models\SecurityAdvisory;
use App\Models\SecurityAdvisoryMatch;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->organization = Organization::factory()->create();
    $this->package = Package::factory()->create([
        'organization_uuid' => $this->organization->uuid,
        'name' => 'monolog/monolog',
    ]);
});

it('fetches and stores advisories from Packagist', function () {
    Queue::fake(ScanPackageVersionsJob::class);

    Http::fake([
        'packagist.org/api/security-advisories/*' => Http::response([
            'advisories' => [
                'monolog/monolog' => [
                    [
                        'advisoryId' => 'PKSA-001',
                        'packageName' => 'monolog/monolog',
                        'title' => 'Remote Code Execution',
                        'link' => 'https://example.com/advisory/1',
                        'cve' => 'CVE-2024-0001',
                        'affectedVersions' => '>=1.0,<1.5.2',
                        'sources' => [['name' => 'GitHub', 'remoteId' => 'GHSA-xxxx']],
                        'reportedAt' => '2024-01-15T00:00:00+00:00',
                        'composerRepository' => 'https://packagist.org',
                        'severity' => 'high',
                    ],
                ],
            ],
        ]),
    ]);

    SyncAdvisoriesJob::dispatchSync();

    expect(SecurityAdvisory::count())->toBe(1);

    $advisory = SecurityAdvisory::first();
    expect($advisory->advisory_id)->toBe('PKSA-001');
    expect($advisory->package_name)->toBe('monolog/monolog');
    expect($advisory->title)->toBe('Remote Code Execution');
    expect($advisory->cve)->toBe('CVE-2024-0001');
    expect($advisory->affected_versions)->toBe('>=1.0,<1.5.2');
    expect($advisory->severity->value)->toBe('high');

    $metadata = AdvisorySyncMetadata::first();
    expect($metadata->last_synced_at)->not->toBeNull();
    expect($metadata->advisories_count)->toBe(1);
});

it('updates existing advisories on subsequent sync', function () {
    Queue::fake(ScanPackageVersionsJob::class);

    SecurityAdvisory::factory()->create([
        'advisory_id' => 'PKSA-001',
        'package_name' => 'monolog/monolog',
        'title' => 'Old Title',
        'severity' => 'medium',
    ]);

    Http::fake([
        'packagist.org/api/security-advisories/*' => Http::response([
            'advisories' => [
                'monolog/monolog' => [
                    [
                        'advisoryId' => 'PKSA-001',
                        'packageName' => 'monolog/monolog',
                        'title' => 'Updated Title',
                        'affectedVersions' => '>=1.0,<2.0',
                        'severity' => 'critical',
                    ],
                ],
            ],
        ]),
    ]);

    SyncAdvisoriesJob::dispatchSync();

    expect(SecurityAdvisory::count())->toBe(1);

    $advisory = SecurityAdvisory::first();
    expect($advisory->title)->toBe('Updated Title');
    expect($advisory->severity->value)->toBe('critical');
});

it('dispatches scans only for active organizations with auditing enabled', function () {
    Queue::fake(ScanPackageVersionsJob::class);

    Http::fake([
        'packagist.org/api/security-advisories/*' => Http::response([
            'advisories' => [
                'some/package' => [
                    [
                        'advisoryId' => 'PKSA-002',
                        'packageName' => 'some/package',
                        'title' => 'Test Advisory',
                        'affectedVersions' => '>=1.0',
                        'severity' => 'low',
                    ],
                ],
            ],
        ]),
    ]);

    $deletedOrganization = Organization::factory()->create();
    Package::factory()->withoutRepository()->forOrganization($deletedOrganization)->create();
    $deletedOrganization->delete();

    $disabledOrganization = Organization::factory()->create(['security_audits_enabled' => false]);
    Package::factory()->withoutRepository()->forOrganization($disabledOrganization)->create();

    SyncAdvisoriesJob::dispatchSync();

    Queue::assertPushed(ScanPackageVersionsJob::class, 1);
    Queue::assertPushed(ScanPackageVersionsJob::class, fn ($job) => $job->package->is($this->package));
});

it('does not dispatch scan jobs when no changes', function () {
    Queue::fake(ScanPackageVersionsJob::class);

    AdvisorySyncMetadata::create([
        'last_synced_at' => now(),
        'last_updated_since' => now()->subHour()->timestamp,
        'advisories_count' => 0,
    ]);

    Http::fake([
        'packagist.org/api/security-advisories/*' => Http::response([
            'advisories' => [],
        ]),
    ]);

    SyncAdvisoriesJob::dispatchSync();

    Queue::assertNotPushed(ScanPackageVersionsJob::class);
});

function advisoryFeed(string ...$advisoryIds): array
{
    return ['advisories' => ['monolog/monolog' => array_map(fn (string $advisoryId) => [
        'advisoryId' => $advisoryId,
        'packageName' => 'monolog/monolog',
        'title' => "Advisory {$advisoryId}",
        'affectedVersions' => '>=1.0,<2.0',
        'reportedAt' => '2026-01-15 00:00:00',
        'sources' => [['name' => 'GitHub', 'remoteId' => 'GHSA-xxxx']],
        'severity' => 'high',
    ], $advisoryIds)]];
}

it('removes withdrawn advisories and their matches in the daily full sync', function () {
    Queue::fake(ScanPackageVersionsJob::class);

    Http::fakeSequence('packagist.org/*')
        ->push(advisoryFeed('PKSA-1', 'PKSA-2', 'PKSA-3'))
        ->push(['advisories' => []])
        ->push(advisoryFeed('PKSA-1', 'PKSA-3'));

    SyncAdvisoriesJob::dispatchSync();

    SecurityAdvisoryMatch::factory()->create([
        'security_advisory_uuid' => SecurityAdvisory::where('advisory_id', 'PKSA-2')->value('uuid'),
        'package_version_uuid' => PackageVersion::factory()->forPackage($this->package)->create()->uuid,
    ]);

    // An incremental sync says nothing about advisories it leaves out.
    $this->travel(4)->hours();
    SyncAdvisoriesJob::dispatchSync();
    expect(SecurityAdvisory::count())->toBe(3);

    $this->travel(20)->hours();
    SyncAdvisoriesJob::dispatchSync();

    expect(SecurityAdvisory::orderBy('advisory_id')->pluck('advisory_id')->all())->toBe(['PKSA-1', 'PKSA-3'])
        ->and(SecurityAdvisoryMatch::count())->toBe(0);

    // A withdrawn advisory can change what resolves the remaining ones.
    Queue::assertPushed(ScanPackageVersionsJob::class, 2);
});

it('keeps stored advisories when the full feed looks incomplete', function () {
    SecurityAdvisory::factory()->count(3)->create();

    Http::fake(['packagist.org/*' => Http::response(['advisories' => []])]);

    expect(fn () => SyncAdvisoriesJob::dispatchSync())->toThrow(AdvisorySyncException::class);

    expect(SecurityAdvisory::count())->toBe(3)
        ->and(AdvisorySyncMetadata::first()->last_full_sync_at)->toBeNull();
});

it('records a failed sync without moving on, and clears it after a success', function () {
    Queue::fake(ScanPackageVersionsJob::class);

    Http::fakeSequence('packagist.org/*')
        ->push('<html>Maintenance</html>')
        ->push(advisoryFeed('PKSA-1'));

    expect(fn () => SyncAdvisoriesJob::dispatchSync())->toThrow(AdvisorySyncException::class);

    $metadata = AdvisorySyncMetadata::first();
    expect($metadata->last_failed_at)->not->toBeNull()
        ->and($metadata->last_synced_at)->toBeNull()
        ->and($metadata->last_updated_since)->toBeNull();

    SyncAdvisoriesJob::dispatchSync();

    expect($metadata->refresh()->last_failed_at)->toBeNull()
        ->and($metadata->last_synced_at)->not->toBeNull();
});

it('asks for changes since before the previous sync started', function () {
    Queue::fake(ScanPackageVersionsJob::class);
    $this->freezeSecond();
    $startedAt = now()->timestamp;

    Http::fake(['packagist.org/*' => Http::response(advisoryFeed('PKSA-1'))]);

    SyncAdvisoriesJob::dispatchSync();
    $this->travel(4)->hours();
    SyncAdvisoriesJob::dispatchSync();

    expect(Http::recorded()->last()[0]['updatedSince'])->toEqual($startedAt - 600);
});

it('queues scans when syncing in the foreground', function () {
    Queue::fake(ScanPackageVersionsJob::class);
    Http::fake(['packagist.org/*' => Http::response(advisoryFeed('PKSA-1'))]);

    $this->artisan('security:sync-advisories --sync')->assertSuccessful();

    Queue::assertPushed(ScanPackageVersionsJob::class, 1);
});

it('queues scans for advisories that an earlier fetch stored without scanning', function () {
    Queue::fake(ScanPackageVersionsJob::class);
    Http::fake(['packagist.org/*' => Http::response(advisoryFeed('PKSA-1'))]);

    app(FetchAdvisoriesAction::class)->handle();
    Queue::assertNotPushed(ScanPackageVersionsJob::class);

    SyncAdvisoriesJob::dispatchSync();
    Queue::assertPushed(ScanPackageVersionsJob::class, 1);

    SyncAdvisoriesJob::dispatchSync();
    Queue::assertPushed(ScanPackageVersionsJob::class, 1);
});
