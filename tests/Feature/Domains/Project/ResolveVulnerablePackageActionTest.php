<?php

use App\Domains\Project\Actions\ResolveVulnerablePackageAction;
use App\Domains\Project\Contracts\Enums\PackageResolution;

function resolveVulnerable(string $version, array $affected, array $requirers = [])
{
    return app(ResolveVulnerablePackageAction::class)->handle($version, $affected, array_map(
        fn (array $requirer) => ['name' => $requirer[0], 'constraint' => $requirer[1]],
        $requirers,
    ));
}

it('updates when every requirement allows a fixed version', function () {
    $resolution = resolveVulnerable('1.2.0.0', ['>=1.0,<1.2.5'], [['', '^1.0'], ['a/b', '>=1.1']]);

    expect($resolution->resolution)->toBe(PackageResolution::Update)
        ->and($resolution->fixedIn)->toBe('1.2.5')
        ->and($resolution->blockers)->toBe([]);
});

it('looks for a version that no advisory affects', function () {
    expect(resolveVulnerable('1.2.0.0', ['<1.2.5', '>=1.2.5,<1.4.0'], [['', '^1.0']])->fixedIn)->toBe('1.4.0');
});

it('never suggests an older version', function () {
    expect(resolveVulnerable('2.3.0.0', ['>=1.0,<1.5.0|>=2.0,<2.4.0'], [['', '*']])->fixedIn)->toBe('2.4.0');
});

it('asks for a new constraint when only composer.json is in the way', function () {
    $resolution = resolveVulnerable('1.2.0.0', ['<2.1'], [['', '^1.0'], ['a/b', '^1.0 || ^2.0']]);

    expect($resolution->resolution)->toBe(PackageResolution::RaiseConstraint)
        ->and($resolution->fixedIn)->toBe('2.1.0')
        ->and($resolution->blockers)->toBe([['name' => '', 'constraint' => '^1.0']]);
});

it('names the packages that hold a fix back', function () {
    $resolution = resolveVulnerable('1.2.0.0', ['<2.1'], [['a/strict', '^1.0'], ['a/open', '>=1.0']]);

    expect($resolution->resolution)->toBe(PackageResolution::Blocked)
        ->and($resolution->blockers)->toBe([['name' => 'a/strict', 'constraint' => '^1.0']]);
});

it('names packages that only together rule out a fix', function () {
    // Each allows a version from 1.5 on, but not the same one.
    $resolution = resolveVulnerable('1.2.0.0', ['<1.5'], [['a/old', '<1.5 || >=2.0'], ['a/new', '<2.0']]);

    expect($resolution->resolution)->toBe(PackageResolution::Blocked)
        ->and(array_column($resolution->blockers, 'name'))->toBe(['a/old', 'a/new']);
});

it('says when no version is fixed', function () {
    expect(resolveVulnerable('1.2.0.0', ['>=1.0'], [['', '^1.0']])->resolution)->toBe(PackageResolution::NoFix);
});

it('does not guess about branches and unreadable constraints', function (string $version, string $constraint) {
    expect(resolveVulnerable($version, ['<2.0'], [['', $constraint]])->resolution)->toBe(PackageResolution::Unknown);
})->with([
    ['dev-main', '^1.0'],
    ['1.0.0.0', 'not a constraint'],
]);
