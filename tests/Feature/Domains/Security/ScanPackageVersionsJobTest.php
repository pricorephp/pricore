<?php

use App\Domains\Activity\Actions\RecordActivityTask;
use App\Domains\Activity\Contracts\Enums\ActivityType;
use App\Domains\Security\Actions\MatchAdvisoriesForPackageAction;
use App\Domains\Security\Jobs\ScanPackageVersionsJob;
use App\Domains\Security\Jobs\SendVulnerabilityNotificationJob;
use App\Models\ActivityLog;
use App\Models\Mirror;
use App\Models\Organization;
use App\Models\Package;
use App\Models\PackageVersion;
use App\Models\SecurityAdvisory;
use App\Models\SecurityAdvisoryMatch;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

it('skips queued scans when the organization is deleted or auditing is disabled', function (string $change) {
    Notification::fake();
    $organization = Organization::factory()->create();
    $package = Package::factory()->withoutRepository()->forOrganization($organization)->create();
    $payload = serialize(new ScanPackageVersionsJob($package->load('organization')));

    if ($change === 'deleted') {
        $organization->delete();
    } else {
        $organization->update(['security_audits_enabled' => false]);
    }

    $this->mock(MatchAdvisoriesForPackageAction::class)->shouldNotReceive('handle');
    $this->mock(RecordActivityTask::class)->shouldNotReceive('handle');

    app()->call([unserialize($payload), 'handle']);

    Notification::assertNothingSent();
})->with(['deleted', 'disabled']);

it('scans packages for active organizations with auditing enabled', function () {
    $organization = Organization::factory()->create(['security_audits_enabled' => true]);
    $package = Package::factory()->withoutRepository()->forOrganization($organization)->create();

    $this->mock(MatchAdvisoriesForPackageAction::class)
        ->shouldReceive('handle')->once()->withArgs(fn (Package $scanned) => $scanned->is($package))->andReturn([]);
    $this->mock(RecordActivityTask::class)->shouldNotReceive('handle');

    ScanPackageVersionsJob::dispatchSync($package);
});

it('reports only new matches on the latest stable and dev versions', function () {
    Queue::fake([SendVulnerabilityNotificationJob::class]);
    $organization = Organization::factory()->create();
    $package = Package::factory()->withoutRepository()->forOrganization($organization)->create(['name' => 'acme/billing']);
    PackageVersion::factory()->forPackage($package)->create(['version' => '1.0.0', 'normalized_version' => '1.0.0.0']);
    PackageVersion::factory()->forPackage($package)->create(['version' => '2.0.0', 'normalized_version' => '2.0.0.0']);
    SecurityAdvisory::factory()->forPackage('acme/billing')->affectedVersions('<2.0.0')->create();

    ScanPackageVersionsJob::dispatchSync($package);

    expect(SecurityAdvisoryMatch::count())->toBe(1)
        ->and(ActivityLog::where('type', ActivityType::VulnerabilitiesDetected)->count())->toBe(0);
    Queue::assertNothingPushed();

    SecurityAdvisory::factory()->forPackage('acme/billing')->affectedVersions('<3.0.0')->create();

    ScanPackageVersionsJob::dispatchSync($package);

    expect(ActivityLog::where('type', ActivityType::VulnerabilitiesDetected)->sole()->properties['matches_created'])->toBe(1);
    Queue::assertPushed(SendVulnerabilityNotificationJob::class, fn (SendVulnerabilityNotificationJob $job) => $job->organizationUuid === $organization->uuid);
});

it('does not report matches on dev versions of mirrored packages', function () {
    Queue::fake([SendVulnerabilityNotificationJob::class]);
    $organization = Organization::factory()->create();
    $package = Package::factory()->withoutRepository()->forOrganization($organization)->create([
        'name' => 'acme/billing',
        'mirror_uuid' => Mirror::factory()->forOrganization($organization)->create()->uuid,
    ]);
    PackageVersion::factory()->forPackage($package)->create(['version' => '2.0.0', 'normalized_version' => '2.0.0.0']);
    PackageVersion::factory()->forPackage($package)->create(['version' => '1.x-dev', 'normalized_version' => '1.9999999.9999999.9999999-dev']);
    SecurityAdvisory::factory()->forPackage('acme/billing')->affectedVersions('<2.0.0')->create();

    ScanPackageVersionsJob::dispatchSync($package);

    expect(SecurityAdvisoryMatch::count())->toBe(1)
        ->and(ActivityLog::where('type', ActivityType::VulnerabilitiesDetected)->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('does not schedule a notification when notifications are disabled', function () {
    Queue::fake([SendVulnerabilityNotificationJob::class]);
    $organization = Organization::factory()->create(['security_notifications_enabled' => false]);
    $package = Package::factory()->withoutRepository()->forOrganization($organization)->create(['name' => 'acme/billing']);
    PackageVersion::factory()->forPackage($package)->create(['version' => '1.0.0', 'normalized_version' => '1.0.0.0']);
    SecurityAdvisory::factory()->forPackage('acme/billing')->affectedVersions('<2.0.0')->create();

    ScanPackageVersionsJob::dispatchSync($package);

    expect(ActivityLog::where('type', ActivityType::VulnerabilitiesDetected)->count())->toBe(1);
    Queue::assertNothingPushed();
});
