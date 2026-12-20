<?php

namespace App\Domains\Telemetry\Contracts\Data;

use Spatie\LaravelData\Attributes\MapOutputName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

/**
 * The anonymous daily report, schema 1. The telemetry service rejects reports
 * that don't match this shape exactly: change it there, in the tests and in
 * docs/self-hosting/telemetry.md together.
 */
#[MapOutputName(SnakeCaseMapper::class)]
class TelemetryReportData extends Data
{
    public const int SCHEMA = 1;

    /**
     * @param  array{dist: bool, mcp: bool, reverb: bool, mail: bool, github_oauth: bool, gitlab_oauth: bool, on_demand_mirrors: bool}  $features
     * @param  array{
     *     users: string,
     *     organizations: string,
     *     repositories: array{github: string, gitlab: string, bitbucket: string, git: string},
     *     packages: array{repository: string, mirror: string, upload: string},
     *     versions: string,
     *     downloads_30d: string,
     *     access_tokens: string,
     * }  $counts
     */
    public function __construct(
        public int $schema,
        public string $instanceId,
        public string $pricoreVersion,
        public string $phpVersion,
        public string $installMethod,
        public string $os,
        public string $arch,
        public string $database,
        public string $queue,
        public string $distDisk,
        public array $features,
        public array $counts,
    ) {}
}
