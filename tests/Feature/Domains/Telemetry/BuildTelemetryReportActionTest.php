<?php

use App\Domains\Repository\Contracts\Enums\GitProvider;
use App\Domains\Telemetry\Actions\BuildTelemetryReportAction;
use App\Domains\Telemetry\Actions\ResolveInstanceIdAction;
use App\Domains\Telemetry\Support\Bucket;
use App\Models\AccessToken;
use App\Models\Mirror;
use App\Models\Organization;
use App\Models\Package;
use App\Models\PackageDownload;
use App\Models\PackageVersion;
use App\Models\Repository;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * @return array<string, mixed>
 */
function telemetryReport(): array
{
    return app(BuildTelemetryReportAction::class)->handle()->toArray();
}

/**
 * Every key of the report, nested keys joined with a dot.
 *
 * @param  array<string, mixed>  $report
 * @return array<int, string>
 */
function telemetryKeys(array $report, string $prefix = ''): array
{
    $keys = [];

    foreach ($report as $key => $value) {
        $keys[] = $prefix.$key;

        if (is_array($value)) {
            array_push($keys, ...telemetryKeys($value, $prefix.$key.'.'));
        }
    }

    return $keys;
}

function seedTelemetryInstallation(): void
{
    config(['app.url' => 'https://registry.acme.example']);

    $user = User::factory()->create(['name' => 'Jane Secret', 'email' => 'jane@acme.example']);
    $organization = Organization::factory()->create(['name' => 'Acme Secret Org', 'slug' => 'acme-secret-org', 'owner_uuid' => $user->uuid]);
    joinOrganization($organization, $user);

    $repository = Repository::factory()->forOrganization($organization)->github()->create([
        'name' => 'secret-repository',
        'repo_identifier' => 'acme-secret/secret-repository',
    ]);
    Repository::factory()->forOrganization($organization)->create([
        'provider' => GitProvider::Git,
        'name' => 'secret-git',
        'repo_identifier' => 'https://git.acme.example/secret-git.git',
    ]);
    $package = Package::factory()->forOrganization($organization)->forRepository($repository)->create(['name' => 'acme/secret-package']);
    PackageVersion::factory()->create(['package_uuid' => $package->uuid]);
    PackageDownload::factory()->forOrganization($organization)->forPackage($package)->create();

    $mirror = Mirror::factory()->forOrganization($organization)->create(['name' => 'Secret Mirror', 'url' => 'https://mirror.acme.example']);
    Package::factory()->forOrganization($organization)->withoutRepository()->create(['name' => 'acme/secret-mirrored', 'mirror_uuid' => $mirror->uuid]);
    Package::factory()->forOrganization($organization)->artifact()->create(['name' => 'acme/secret-upload']);

    AccessToken::factory()->forOrganization($organization)->neverExpires()->create(['name' => 'Secret Token']);
}

it('has exactly the keys of schema 1', function () {
    seedTelemetryInstallation();

    // Adding a field changes the schema: update the telemetry service, this list and docs/self-hosting/telemetry.md together.
    expect(telemetryKeys(telemetryReport()))->toBe([
        'schema',
        'instance_id',
        'pricore_version',
        'php_version',
        'install_method',
        'os',
        'arch',
        'database',
        'queue',
        'dist_disk',
        'features',
        'features.dist',
        'features.mcp',
        'features.reverb',
        'features.mail',
        'features.github_oauth',
        'features.gitlab_oauth',
        'features.on_demand_mirrors',
        'counts',
        'counts.users',
        'counts.organizations',
        'counts.repositories',
        'counts.repositories.github',
        'counts.repositories.gitlab',
        'counts.repositories.bitbucket',
        'counts.repositories.git',
        'counts.packages',
        'counts.packages.repository',
        'counts.packages.mirror',
        'counts.packages.upload',
        'counts.versions',
        'counts.downloads_30d',
        'counts.access_tokens',
    ]);
});

it('passes the telemetry service validation', function (bool $seeded) {
    if ($seeded) {
        seedTelemetryInstallation();
    }

    $report = telemetryReport();
    $uuid = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i';
    $slug = '/^[a-z0-9_-]{1,32}$/';

    expect($report['schema'])->toBe(1)
        ->and($report['instance_id'])->toMatch($uuid)
        ->and($report['pricore_version'])->toMatch('/^[0-9A-Za-z.+_-]{1,32}$/')
        ->and($report['php_version'])->toMatch('/^\d{1,2}\.\d{1,2}$/')
        ->and($report['install_method'])->toBeIn(['docker', 'source'])
        ->and($report['os'])->toBeIn(['linux', 'darwin', 'windows', 'bsd', 'solaris', 'unknown'])
        ->and($report['arch'])->toMatch('/^[a-z0-9_]{1,16}$/')
        ->and($report['database'])->toBeIn(['sqlite', 'mysql', 'mariadb', 'pgsql', 'sqlsrv'])
        ->and($report['queue'])->toMatch($slug)
        ->and($report['dist_disk'])->toMatch($slug);

    foreach ($report['features'] as $enabled) {
        expect($enabled)->toBeBool();
    }

    $counts = [
        $report['counts']['users'],
        $report['counts']['organizations'],
        ...array_values($report['counts']['repositories']),
        ...array_values($report['counts']['packages']),
        $report['counts']['versions'],
        $report['counts']['downloads_30d'],
        $report['counts']['access_tokens'],
    ];

    foreach ($counts as $count) {
        expect($count)->toBeIn(Bucket::ALL);
    }

    expect(strlen((string) json_encode($report)))->toBeLessThan(8 * 1024);
})->with([
    'empty installation' => false,
    'seeded installation' => true,
]);

it('contains no names, URLs or e-mail addresses', function () {
    seedTelemetryInstallation();

    $json = strtolower((string) json_encode(telemetryReport()));

    foreach (['secret', 'acme', 'jane', '@', 'http', 'github.com', 'registry'] as $needle) {
        expect($json)->not->toContain($needle);
    }
});

it('counts repositories, packages and recent activity', function () {
    $organization = Organization::factory()->create();

    Repository::factory()->forOrganization($organization)->count(3)->create(['provider' => GitProvider::GitHub]);
    $repository = Repository::factory()->forOrganization($organization)->create(['provider' => GitProvider::Git]);

    Package::factory()->forOrganization($organization)->forRepository($repository)->count(2)->create();
    Package::factory()->forOrganization($organization)->withoutRepository()->create(['mirror_uuid' => Mirror::factory()->forOrganization($organization)]);
    Package::factory()->forOrganization($organization)->artifact()->count(6)->create();

    PackageDownload::factory()->forOrganization($organization)->count(2)->create(['downloaded_at' => now()->subDays(29)]);
    PackageDownload::factory()->forOrganization($organization)->count(3)->create(['downloaded_at' => now()->subDays(31)]);

    AccessToken::factory()->forOrganization($organization)->neverExpires()->create();
    AccessToken::factory()->forOrganization($organization)->expired()->create();

    $counts = telemetryReport()['counts'];

    expect($counts['repositories'])->toBe(['github' => '2-5', 'gitlab' => '0', 'bitbucket' => '0', 'git' => '1'])
        ->and($counts['packages'])->toBe(['repository' => '2-5', 'mirror' => '1', 'upload' => '6-10'])
        ->and($counts['downloads_30d'])->toBe('2-5')
        ->and($counts['access_tokens'])->toBe('1')
        ->and($counts['organizations'])->toBe('1');
});

it('reports the version, install method and features from the configuration', function () {
    config([
        'app.version' => 'v1.14.2',
        'pricore.telemetry.install_method' => 'docker',
        'pricore.dist.enabled' => false,
        'mail.default' => 'smtp',
        'services.github.client_id' => 'client-id',
        'services.gitlab.client_id' => null,
        'broadcasting.default' => 'reverb',
    ]);

    $report = telemetryReport();

    expect($report['pricore_version'])->toBe('1.14.2')
        ->and($report['install_method'])->toBe('docker')
        ->and($report['database'])->toBe(DB::connection()->getDriverName())
        ->and($report['features']['dist'])->toBeFalse()
        ->and($report['features']['mail'])->toBeTrue()
        ->and($report['features']['github_oauth'])->toBeTrue()
        ->and($report['features']['gitlab_oauth'])->toBeFalse()
        ->and($report['features']['reverb'])->toBeTrue();
});

it('reports the queue and disk drivers, not the names they are configured under', function () {
    config([
        'queue.default' => 'acme-secret-queue',
        'queue.connections.acme-secret-queue' => ['driver' => 'redis'],
        'pricore.dist.disk' => 'acme-secret-disk',
        'filesystems.disks.acme-secret-disk' => ['driver' => 's3'],
    ]);

    $report = telemetryReport();

    expect($report['queue'])->toBe('redis')
        ->and($report['dist_disk'])->toBe('s3');
});

it('reports unknown for drivers Laravel does not ship', function () {
    config([
        'queue.connections.'.config('queue.default').'.driver' => 'acme-custom-queue',
        'filesystems.disks.'.config('pricore.dist.disk').'.driver' => 'acme-custom-disk',
    ]);

    $report = telemetryReport();

    expect($report['queue'])->toBe('unknown')
        ->and($report['dist_disk'])->toBe('unknown');
});

it('reports dev when the version is unknown', function () {
    config(['app.version' => '']);

    expect(telemetryReport()['pricore_version'])->toBe('dev');
});

it('creates the instance ID once and keeps it', function () {
    $resolveInstanceIdAction = app(ResolveInstanceIdAction::class);

    $instanceId = $resolveInstanceIdAction->handle();

    expect($instanceId)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/')
        ->and($resolveInstanceIdAction->handle())->toBe($instanceId)
        ->and(telemetryReport()['instance_id'])->toBe($instanceId)
        ->and(DB::table('instance_settings')->count())->toBe(1);
});
