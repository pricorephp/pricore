<?php

namespace App\Domains\Telemetry\Actions;

use App\Domains\Repository\Contracts\Enums\GitProvider;
use App\Domains\Telemetry\Contracts\Data\TelemetryReportData;
use App\Domains\Telemetry\Support\Bucket;
use App\Models\AccessToken;
use App\Models\Organization;
use App\Models\Package;
use App\Models\PackageDownload;
use App\Models\PackageVersion;
use App\Models\Repository;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Builds the anonymous report Pricore sends once a day. It holds only
 * instance-level facts and bucketed counts: never names, URLs, e-mail
 * addresses, tokens or hostnames.
 */
class BuildTelemetryReportAction
{
    /**
     * Connection and disk names are chosen by the installation and may identify
     * it, so only Laravel's own driver names are reported.
     */
    private const array QUEUE_DRIVERS = ['sync', 'database', 'beanstalkd', 'sqs', 'redis', 'null', 'deferred', 'background', 'failover'];

    private const array DISK_DRIVERS = ['local', 's3', 'ftp', 'sftp', 'scoped'];

    public function __construct(
        protected ResolveInstanceIdAction $resolveInstanceIdAction,
    ) {}

    public function handle(): TelemetryReportData
    {
        return new TelemetryReportData(
            schema: TelemetryReportData::SCHEMA,
            instanceId: $this->resolveInstanceIdAction->handle(),
            pricoreVersion: $this->pricoreVersion(),
            phpVersion: PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION,
            installMethod: config('pricore.telemetry.install_method') === 'docker' ? 'docker' : 'source',
            os: strtolower(PHP_OS_FAMILY),
            arch: $this->arch(),
            database: DB::connection()->getDriverName(),
            queue: $this->knownDriver(config('queue.connections.'.config('queue.default').'.driver'), self::QUEUE_DRIVERS),
            distDisk: $this->knownDriver(config('filesystems.disks.'.config('pricore.dist.disk').'.driver'), self::DISK_DRIVERS),
            features: [
                'dist' => (bool) config('pricore.dist.enabled'),
                'mcp' => (bool) config('pricore.mcp.enabled'),
                'reverb' => config('broadcasting.default') === 'reverb',
                'mail' => ! in_array(config('mail.default'), ['log', 'array'], true),
                'github_oauth' => filled(config('services.github.client_id')),
                'gitlab_oauth' => filled(config('services.gitlab.client_id')),
                'on_demand_mirrors' => (bool) config('pricore.mirrors.on_demand_enabled'),
            ],
            counts: [
                'users' => Bucket::of(User::query()->count()),
                'organizations' => Bucket::of(Organization::query()->count()),
                'repositories' => $this->repositoryCounts(),
                'packages' => [
                    'repository' => Bucket::of(Package::query()->whereNotNull('repository_uuid')->count()),
                    'mirror' => Bucket::of(Package::query()->whereNotNull('mirror_uuid')->count()),
                    'upload' => Bucket::of(Package::query()->where('is_artifact', true)->count()),
                ],
                'versions' => Bucket::of(PackageVersion::query()->count()),
                'downloads_30d' => Bucket::of(PackageDownload::query()->where('downloaded_at', '>=', now()->subDays(30))->count()),
                'access_tokens' => Bucket::of(AccessToken::query()->valid()->count()),
            ],
        );
    }

    private function pricoreVersion(): string
    {
        $version = preg_replace('/^(v|release[-_]?)/i', '', (string) config('app.version')) ?? '';
        $version = substr(preg_replace('/[^0-9A-Za-z.+_-]/', '', $version) ?? '', 0, 32);

        return $version !== '' ? $version : 'dev';
    }

    /**
     * @return array{github: string, gitlab: string, bitbucket: string, git: string}
     */
    private function repositoryCounts(): array
    {
        /** @var array<string, int> $counts */
        $counts = Repository::query()
            ->where('provides_packages', true)
            ->toBase()
            ->select('provider', DB::raw('count(*) as aggregate'))
            ->groupBy('provider')
            ->pluck('aggregate', 'provider')
            ->all();

        return [
            'github' => Bucket::of((int) ($counts[GitProvider::GitHub->value] ?? 0)),
            'gitlab' => Bucket::of((int) ($counts[GitProvider::GitLab->value] ?? 0)),
            'bitbucket' => Bucket::of((int) ($counts[GitProvider::Bitbucket->value] ?? 0)),
            'git' => Bucket::of((int) ($counts[GitProvider::Git->value] ?? 0)),
        ];
    }

    private function arch(): string
    {
        $arch = substr(preg_replace('/[^a-z0-9_]/', '', strtolower(php_uname('m'))) ?? '', 0, 16);

        return $arch !== '' ? $arch : 'unknown';
    }

    /**
     * @param  array<int, string>  $drivers
     */
    private function knownDriver(mixed $driver, array $drivers): string
    {
        return in_array($driver, $drivers, true) ? $driver : 'unknown';
    }
}
