<?php

use App\Domains\Organization\Contracts\Enums\OrganizationRole;
use App\Domains\Security\Actions\AssessVersionExposureAction;
use App\Domains\Security\Actions\MatchAdvisoriesForPackageAction;
use App\Domains\Security\Contracts\Enums\AdvisoryExposure;
use App\Domains\Security\Contracts\Enums\AdvisorySeverity;
use App\Models\Organization;
use App\Models\Package;
use App\Models\PackageVersion;
use App\Models\SecurityAdvisory;
use App\Models\SecurityAdvisoryMatch;

beforeEach(function () {
    $this->organization = Organization::factory()->create(['slug' => 'acme']);
    joinOrganization($this->organization, $this->organization->owner, OrganizationRole::Owner);
    $this->package = Package::factory()->forOrganization($this->organization)->create(['name' => 'acme/app']);
    $this->version = fn (string $version, array $composerJson) => PackageVersion::factory()->forPackage($this->package)->create([
        'version' => $version,
        'normalized_version' => str_starts_with($version, 'dev-') ? $version : "{$version}.0",
        'composer_json' => $composerJson,
    ]);
    $this->scan = fn () => app(MatchAdvisoriesForPackageAction::class)->handle($this->package);
});

it('assesses whether a constraint allows fixed versions', function (string $constraint, array $affected, bool $isAvoidable, array $fixedVersions) {
    $versionExposureData = app(AssessVersionExposureAction::class)->handle($constraint, $affected);

    expect($versionExposureData->isAvoidable)->toBe($isAvoidable)
        ->and($versionExposureData->fixedVersions)->toBe($fixedVersions);
})->with([
    'fix allowed' => ['^7.0', ['>=7.0,<7.4.5'], true, ['7.4.5']],
    'fix in a later minor' => ['~7.3.0', ['>=7.0,<7.4.5'], false, ['7.4.5']],
    'fix in the next major' => ['^5.0', ['<6.5.8|>=7.0,<7.4.5'], false, ['6.5.8']],
    'pinned to an affected version' => ['7.4.4', ['<7.4.5'], false, ['7.4.5']],
    'fix in every release line' => ['^6.0 || ^7.0', ['>=6.0,<6.5.8|>=7.0,<7.4.5'], true, ['6.5.8', '7.4.5']],
    'only an older release line is fixed' => ['^6.0 || ~7.3.0', ['>=6.0,<6.5.8|>=7.0,<7.4.5'], false, ['7.4.5']],
    'fix is affected by another advisory' => ['~7.4.0', ['<7.4.5', '>=7.4.5,<8.0.1'], false, ['8.0.1']],
    'later release line' => ['^1.0 || ^3.0', ['<=1.9.9'], true, []],
    'range that includes its last version' => ['^3.0', ['<=3.0.59'], true, []],
    'never fixed' => ['^1.0', ['>=0.1'], false, []],
    'any version, never fixed' => ['*', ['>=1.0'], false, []],
    'any version, fixed' => ['*', ['<2.0'], true, ['2.0.0']],
    'fix outside the allowed release lines' => ['^1.0 || ^3.0', ['>=1.0,<2.0'], true, []],
    'fix pinned next to an affected version' => ['1.0.0 || 2.0.0', ['<2.0'], true, ['2.0.0']],
    'affected branch' => ['dev-main', ['dev-main'], false, []],
    'every branch affected' => ['dev-main', ['*'], false, []],
    'another branch' => ['dev-main || dev-next', ['dev-main'], true, []],
    'releases next to an affected branch' => ['dev-main || ^1.0', ['dev-main'], true, []],
    'prerelease fix' => ['~2.0.0', ['<3.0.0-beta2'], false, ['3.0.0-beta2']],
]);

it('stores the exposure and fix of each match', function () {
    SecurityAdvisory::factory()->forPackage('lib/old')->affectedVersions('<2.0')->create();
    SecurityAdvisory::factory()->forPackage('lib/new')->affectedVersions('<1.5')->create();
    SecurityAdvisory::factory()->forPackage('lib/dev')->affectedVersions('<2.0')->create();
    SecurityAdvisory::factory()->forPackage('acme/sibling')->affectedVersions('<1.2.4')->create();
    SecurityAdvisory::factory()->forPackage('acme/app')->affectedVersions('<1.2.5')->create();
    ($this->version)('1.2.3', [
        'require' => ['lib/old' => '^1.0', 'lib/new' => '^1.0', 'acme/sibling' => 'self.version'],
        'require-dev' => ['lib/dev' => '^1.0', 'lib/old' => '^2.0'],
    ]);

    ($this->scan)();

    expect(SecurityAdvisoryMatch::all()->mapWithKeys(fn (SecurityAdvisoryMatch $match) => [
        $match->dependency_name ?? 'direct' => [$match->exposure, $match->fixed_in],
    ])->all())->toEqualCanonicalizing([
        'direct' => [AdvisoryExposure::Affected, '1.2.5'],
        'lib/old' => [AdvisoryExposure::Affected, '2.0.0'],
        'lib/new' => [AdvisoryExposure::Avoidable, '1.5.0'],
        'lib/dev' => [AdvisoryExposure::Development, '2.0.0'],
        'acme/sibling' => [AdvisoryExposure::Affected, '1.2.4'],
    ]);
});

it('judges advisories for the same dependency separately', function () {
    $resolved = SecurityAdvisory::factory()->forPackage('lib/a')->affectedVersions('>=1.0,<1.4')->create();
    $open = SecurityAdvisory::factory()->forPackage('lib/a')->affectedVersions('>=1.0,<2.1')->create();
    SecurityAdvisory::factory()->forPackage('lib/a')->affectedVersions('>=2.1,<2.3')->create();
    ($this->version)('1.0.0', ['require' => ['lib/a' => '^1.0']]);
    ($this->scan)();

    expect(SecurityAdvisoryMatch::where('security_advisory_uuid', $resolved->uuid)->sole())
        ->exposure->toBe(AdvisoryExposure::Avoidable)
        ->fixed_in->toBe('1.4.0')
        ->and(SecurityAdvisoryMatch::where('security_advisory_uuid', $open->uuid)->sole())
        ->exposure->toBe(AdvisoryExposure::Affected)
        ->fixed_in->toBe('2.3.0');
});

it('updates the exposure of a match without forgetting it was notified', function () {
    $advisory = SecurityAdvisory::factory()->forPackage('lib/a')->affectedVersions('>=1.0')->create();
    ($this->version)('1.0.0', ['require' => ['lib/a' => '^1.0']]);
    ($this->scan)();
    $match = SecurityAdvisoryMatch::sole();
    expect($match->exposure)->toBe(AdvisoryExposure::Affected)->and($match->fixed_in)->toBeNull();
    $match->update(['notified_at' => now()]);

    $advisory->update(['affected_versions' => '>=1.0,<1.3']);

    expect(($this->scan)())->toBe([]);
    $match->refresh();
    expect($match->exposure)->toBe(AdvisoryExposure::Avoidable)
        ->and($match->fixed_in)->toBe('1.3.0')
        ->and($match->notified_at)->not->toBeNull();
});

it('counts a problem that branches share once and tells how to resolve it', function () {
    foreach ([AdvisorySeverity::Critical, AdvisorySeverity::Low] as $severity) {
        SecurityAdvisory::factory()->forPackage('lib/old')->affectedVersions('<2.0')->create(['severity' => $severity]);
    }
    SecurityAdvisory::factory()->forPackage('lib/new')->affectedVersions('<1.5')->create(['severity' => AdvisorySeverity::High]);
    $composerJson = ['require' => ['lib/old' => '^1.0', 'lib/new' => '^1.0']];
    ($this->version)('1.0.0', $composerJson);
    ($this->version)('dev-main', $composerJson);
    ($this->version)('dev-next', ['require' => ['lib/old' => '^2.0', 'lib/new' => '^1.0']]);
    ($this->scan)();

    $this->actingAs($this->organization->owner)->get('/organizations/acme/security')->assertInertia(fn ($page) => $page
        ->where('stats.totalVulnerabilities', 2)
        ->where('stats.criticalCount', 1)
        ->where('stats.highCount', 0)
        ->where('stats.otherCount', 1)
        ->where('stats.affectedPackages', 1)
        ->where('packages.0.totalCount', 2)
        ->has('packages.0.remedies', 1)
        ->where('packages.0.remedies.0.summary', 'Raise lib/old to a fixed version, such as 2.0.0.')
        ->where('packages.0.remedies.0.highestSeverity', 'critical')
        ->where('packages.0.remedies.0.versions', ['1.0.0', 'dev-main'])
        ->has('packages.0.remedies.0.advisories', 2)
        ->where('packages.0.remedies.0.advisories.0.severity', 'critical')
    );
});

it('leaves packages without required action out unless all advisories are requested', function () {
    SecurityAdvisory::factory()->forPackage('lib/new')->affectedVersions('<1.5')->create();
    ($this->version)('1.0.0', ['require' => ['lib/new' => '^1.0']]);
    ($this->scan)();
    $this->actingAs($this->organization->owner);

    $this->get('/organizations/acme/security')->assertInertia(fn ($page) => $page
        ->where('stats.totalVulnerabilities', 0)
        ->where('stats.otherCount', 1)
        ->has('packages', 0));
    $this->get('/organizations/acme/security?show=all')->assertInertia(fn ($page) => $page
        ->has('packages', 1)
        ->where('packages.0.totalCount', 0)
        ->where('packages.0.otherCount', 1)
        ->where('packages.0.remedies', []));
    $this->get('/organizations/acme/packages?status=vulnerable')->assertInertia(fn ($page) => $page
        ->where('facets.vulnerable', 0));
});
