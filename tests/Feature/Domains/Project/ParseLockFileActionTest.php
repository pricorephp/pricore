<?php

use App\Domains\Project\Actions\ParseLockFileAction;
use App\Domains\Project\Exceptions\InvalidLockFileException;

function parseLock(array $packages, array $require = [], array $dev = [], array $requireDev = []): array
{
    return app(ParseLockFileAction::class)->handle(
        json_encode(['packages' => $packages, 'packages-dev' => $dev]),
        json_encode(['require' => $require, 'require-dev' => $requireDev]),
    );
}

it('reads what is installed and what the project requires', function () {
    $packages = parseLock(
        packages: [['name' => 'Acme/Billing', 'version' => 'v2.1.0']],
        require: ['php' => '^8.2', 'ext-json' => '*', 'acme/billing' => '^2.0'],
        dev: [['name' => 'pestphp/pest', 'version' => '4.0.0']],
        requireDev: ['pestphp/pest' => '^4.0'],
    );

    expect(array_keys($packages))->toBe(['acme/billing', 'pestphp/pest'])
        ->and($packages['acme/billing']->version)->toBe('v2.1.0')
        ->and($packages['acme/billing']->normalizedVersion)->toBe('2.1.0.0')
        ->and($packages['acme/billing']->rootConstraint)->toBe('^2.0')
        ->and($packages['acme/billing']->isDev)->toBeFalse()
        ->and($packages['pestphp/pest']->isDev)->toBeTrue();
});

it('finds the shortest way to an indirect dependency', function () {
    $packages = parseLock(
        packages: [
            ['name' => 'a/direct', 'version' => '1.0.0', 'require' => ['b/middle' => '^1.0']],
            ['name' => 'b/middle', 'version' => '1.0.0', 'require' => ['c/deep' => '^1.0', 'a/direct' => '*']],
            ['name' => 'c/deep', 'version' => '1.0.0'],
            ['name' => 'd/direct', 'version' => '1.0.0', 'require' => ['c/deep' => '^1.0']],
        ],
        require: ['a/direct' => '^1.0', 'd/direct' => '^1.0'],
    );

    expect($packages['a/direct']->dependencyPath)->toBe([])
        ->and($packages['b/middle']->dependencyPath)->toBe(['a/direct'])
        ->and($packages['c/deep']->dependencyPath)->toBe(['d/direct']);
});

it('counts a requirement on a replaced package as one on the package that replaces it', function () {
    $packages = parseLock(
        packages: [
            ['name' => 'laravel/framework', 'version' => 'v12.0.0', 'replace' => ['illuminate/support' => 'self.version', 'other/thing' => '1.0'], 'require' => ['illuminate/support' => 'self.version']],
            ['name' => 'acme/tools', 'version' => '1.0.0', 'require' => ['illuminate/support' => '^12.0', 'other/thing' => '*', 'not/installed' => '*', 'php' => '^8.2']],
            ['name' => 'acme/twin', 'version' => '3.1.0', 'require' => ['acme/tools' => 'self.version']],
        ],
        require: ['acme/tools' => '^1.0'],
    );

    expect($packages['acme/tools']->requirements)->toBe([['name' => 'laravel/framework', 'constraint' => '^12.0', 'as' => 'illuminate/support']])
        ->and($packages['laravel/framework']->requirements)->toBe([])
        ->and($packages['laravel/framework']->dependencyPath)->toBe(['acme/tools'])
        ->and($packages['acme/twin']->requirements)->toBe([['name' => 'acme/tools', 'constraint' => '3.1.0']]);
});

it('keeps apart whether an abandoned package has a replacement', function () {
    $packages = parseLock([
        ['name' => 'a/moved', 'version' => '1.0.0', 'abandoned' => 'b/new'],
        ['name' => 'a/gone', 'version' => '1.0.0', 'abandoned' => true],
        ['name' => 'a/alive', 'version' => 'dev-main', 'abandoned' => false],
    ]);

    expect($packages['a/moved']->abandoned)->toBe('b/new')
        ->and($packages['a/gone']->abandoned)->toBe('')
        ->and($packages['a/alive']->abandoned)->toBeNull()
        ->and($packages['a/alive']->normalizedVersion)->toBe('dev-main');
});

it('explains why a lock file is unreadable', function (string $lockFile, string $message) {
    app(ParseLockFileAction::class)->handle($lockFile, null);
})->throws(InvalidLockFileException::class)->with([
    ["<<<<<<< HEAD\n{}", 'merge conflict'],
    ['{"content-hash": "x"}', 'no list of packages'],
]);

it('knows that a package in require-dev can also be needed in production', function () {
    $packages = parseLock(
        packages: [['name' => 'a/tool', 'version' => '1.0.0', 'require' => ['b/yaml' => '*']], ['name' => 'b/yaml', 'version' => '1.0.0']],
        require: ['a/tool' => '^1.0'],
        requireDev: ['b/yaml' => '^1.0'],
    );

    expect($packages['b/yaml']->isDev)->toBeFalse()
        ->and($packages['b/yaml']->isRootDev)->toBeTrue()
        ->and($packages['a/tool']->isRootDev)->toBeFalse();
});
