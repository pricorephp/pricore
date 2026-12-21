<?php

use App\Domains\Activity\Contracts\Enums\SecurityEventType;
use App\Domains\Activity\Events\SecurityEventOccurred;
use App\Domains\Organization\Contracts\Enums\OrganizationRole;
use App\Domains\Security\Contracts\Enums\AdvisorySeverity;
use App\Domains\Security\Jobs\SendVulnerabilityNotificationJob;
use App\Models\Mirror;
use App\Models\Organization;
use App\Models\Package;
use App\Models\PackageVersion;
use App\Models\SecurityAdvisory;
use App\Models\SecurityAdvisoryMatch;
use App\Models\SecurityDismissal;
use App\Models\User;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->organization = Organization::factory()->create(['slug' => 'acme']);
    $this->owner = $this->organization->owner;
    joinOrganization($this->organization, $this->owner, OrganizationRole::Owner);
    $this->package = Package::factory()->forOrganization($this->organization)->create(['name' => 'acme/app']);
    $this->version = PackageVersion::factory()->forPackage($this->package)->create(['version' => '1.0.0', 'normalized_version' => '1.0.0.0']);
    $this->affect = function (?string $dependencyName = 'Lib/A'): SecurityAdvisory {
        $match = SecurityAdvisoryMatch::factory()->create([
            'package_version_uuid' => $this->version->uuid,
            'dependency_name' => $dependencyName,
        ]);

        return $match->advisory;
    };
    $this->dismiss = fn (array $data, ?User $user = null) => $this->actingAs($user ?? $this->owner)->post('/organizations/acme/security/dismissals', [
        'package' => $this->package->uuid,
        'dependency_name' => 'Lib/A',
        'reason' => 'accepted_risk',
        ...$data,
    ]);
    $this->total = function (): int {
        $total = null;
        $this->actingAs($this->owner)->get('/organizations/acme/security')->assertInertia(function ($page) use (&$total) {
            $total = $page->toArray()['props']['stats']['totalVulnerabilities'];
        });

        return $total;
    };
});

it('leaves dismissed advisories out everywhere until they are restored', function () {
    Event::fake([SecurityEventOccurred::class]);
    $dismissed = ($this->affect)();
    ($this->affect)();

    ($this->dismiss)(['advisories' => [$dismissed->uuid], 'note' => 'Only used in a script'])->assertSessionHasNoErrors()->assertRedirect();

    expect(($this->total)())->toBe(1);
    $this->get('/organizations/acme/security?show=dismissed')->assertInertia(fn ($page) => $page
        ->has('packages', 0)
        ->has('dismissals', 1)
        ->where('dismissals.0.packageName', 'acme/app')
        ->where('dismissals.0.reasonLabel', 'Risk accepted')
        ->where('dismissals.0.note', 'Only used in a script')
        ->where('dismissals.0.dismissedBy', $this->owner->name)
        ->where('dismissals.0.advisoryTitles', [$dismissed->title]));
    $this->get("/organizations/acme/packages/{$this->package->uuid}")->assertInertia(fn ($page) => $page
        ->where('versions.data.0.vulnerabilityCount', 1)
        ->where('versions.data.0.affectedCount', 1));

    $this->delete('/organizations/acme/security/dismissals', ['dismissals' => [SecurityDismissal::sole()->uuid]])->assertRedirect();

    expect(($this->total)())->toBe(2);
    Event::assertDispatched(SecurityEventOccurred::class, fn (SecurityEventOccurred $event) => $event->type === SecurityEventType::VulnerabilitiesDismissed
        && $event->actor->is($this->owner)
        && $event->changes['after']['advisories'] === [$dismissed->advisory_id]);
    Event::assertDispatched(SecurityEventOccurred::class, fn (SecurityEventOccurred $event) => $event->type === SecurityEventType::VulnerabilitiesRestored);
});

it('filters dismissed advisories by severity and source', function (string $filter, array $packageNames) {
    $mirrored = Package::factory()->withoutRepository()->forOrganization($this->organization)->create([
        'name' => 'vendor/mirrored',
        'mirror_uuid' => Mirror::factory()->forOrganization($this->organization)->create()->uuid,
    ]);
    foreach ([[$this->package, AdvisorySeverity::High], [$mirrored, AdvisorySeverity::Low]] as [$package, $severity]) {
        SecurityDismissal::create([
            'package_uuid' => $package->uuid,
            'security_advisory_uuid' => SecurityAdvisory::factory()->severity($severity)->create()->uuid,
            'reason' => 'accepted_risk',
        ]);
    }

    $this->actingAs($this->owner)->get("/organizations/acme/security?show=dismissed{$filter}")->assertInertia(fn ($page) => $page
        ->where('dismissals', fn ($dismissals) => $dismissals->pluck('packageName')->sort()->values()->all() === $packageNames));
})->with([
    'no filter' => ['', ['acme/app', 'vendor/mirrored']],
    'severity' => ['&severity=high', ['acme/app']],
    'own packages' => ['&source=own', ['acme/app']],
    'mirrored packages' => ['&source=mirror', ['vendor/mirrored']],
]);

it('applies to new versions, but not to other dependencies or new advisories', function () {
    $advisory = ($this->affect)();
    ($this->dismiss)(['advisories' => [$advisory->uuid]]);
    expect(($this->total)())->toBe(0);

    $next = PackageVersion::factory()->forPackage($this->package)->create(['version' => '1.1.0', 'normalized_version' => '1.1.0.0']);
    SecurityAdvisoryMatch::factory()->create(['package_version_uuid' => $next->uuid, 'security_advisory_uuid' => $advisory->uuid, 'dependency_name' => 'lib/a']);
    expect(($this->total)())->toBe(0);

    SecurityAdvisoryMatch::factory()->create(['package_version_uuid' => $next->uuid, 'security_advisory_uuid' => $advisory->uuid, 'dependency_name' => 'lib/b']);
    SecurityAdvisoryMatch::factory()->create(['package_version_uuid' => $next->uuid, 'dependency_name' => 'lib/a']);
    expect(($this->total)())->toBe(2);
});

it('returns after the dismissal expires, and can be dismissed again', function () {
    $advisory = ($this->affect)(null);
    ($this->dismiss)(['advisories' => [$advisory->uuid], 'dependency_name' => null, 'expires_in_days' => 30]);
    expect(($this->total)())->toBe(0);

    $this->travel(31)->days();
    expect(($this->total)())->toBe(1);
    $this->get('/organizations/acme/security?show=dismissed')->assertInertia(fn ($page) => $page->has('dismissals', 0));

    ($this->dismiss)(['advisories' => [$advisory->uuid], 'dependency_name' => null]);
    expect(($this->total)())->toBe(0)->and(SecurityDismissal::sole()->expires_at)->toBeNull();
});

it('sends no email about dismissed advisories', function () {
    Notification::fake();
    $advisory = ($this->affect)();
    ($this->dismiss)(['advisories' => [$advisory->uuid]]);

    SendVulnerabilityNotificationJob::dispatchSync($this->organization->uuid);

    Notification::assertNothingSent();
});

it('lets only admins dismiss and restore', function () {
    $member = User::factory()->create();
    joinOrganization($this->organization, $member);
    $advisory = ($this->affect)();

    ($this->dismiss)(['advisories' => [$advisory->uuid]], $member)->assertForbidden();
    ($this->dismiss)(['advisories' => [$advisory->uuid]])->assertRedirect();
    $this->actingAs($member)->delete('/organizations/acme/security/dismissals', ['dismissals' => [SecurityDismissal::sole()->uuid]])->assertForbidden();
    expect(SecurityDismissal::count())->toBe(1);
});

it('does not reach packages of other organizations', function () {
    $foreignMatch = SecurityAdvisoryMatch::factory()->create();
    $foreignPackage = $foreignMatch->packageVersion->package;
    $foreignDismissal = SecurityDismissal::create([
        'package_uuid' => $foreignPackage->uuid,
        'security_advisory_uuid' => $foreignMatch->security_advisory_uuid,
        'reason' => 'accepted_risk',
    ]);

    ($this->dismiss)(['package' => $foreignPackage->uuid, 'dependency_name' => null, 'advisories' => [$foreignMatch->security_advisory_uuid]])->assertNotFound();
    ($this->dismiss)(['advisories' => [$foreignMatch->security_advisory_uuid]])->assertSessionHasErrors('advisories');
    $this->delete('/organizations/acme/security/dismissals', ['dismissals' => [$foreignDismissal->uuid]]);

    expect(SecurityDismissal::sole()->is($foreignDismissal))->toBeTrue();
});
