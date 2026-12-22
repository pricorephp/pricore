<?php

namespace App\Domains\Security\Actions;

use App\Domains\Security\Contracts\Data\VersionExposureData;
use App\Domains\Security\Contracts\Enums\AdvisoryExposure;
use App\Domains\Security\Contracts\Enums\AdvisoryMatchType;
use App\Models\Package;
use App\Models\PackageVersion;
use App\Models\SecurityAdvisory;
use App\Models\SecurityAdvisoryMatch;
use Composer\Semver\Semver;
use Composer\Semver\VersionParser;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class MatchAdvisoriesForPackageAction
{
    private const int CHUNK_SIZE = 100;

    /** @var array<string, VersionExposureData> */
    private array $assessments = [];

    public function __construct(
        protected AssessVersionExposureAction $assessVersionExposureAction,
    ) {}

    /**
     * @return array<string, int> New matches per version with at least one new match.
     */
    public function handle(Package $package, bool $pendingOnly = false, ?string $versionUuid = null): array
    {
        $query = $package->versions()->orderBy('uuid');

        if ($pendingOnly) {
            $query->whereNotNull('pending_scan_uuid');
        }

        if ($versionUuid !== null) {
            $query->whereKey($versionUuid);
        }

        $created = [];
        $this->assessments = [];

        // Read outside the transactions: on MySQL a read before the lock would
        // fix the snapshot and hide the matches of the scan it waited for.
        foreach ($query->pluck('uuid')->chunk(self::CHUNK_SIZE) as $versionUuids) {
            // Serialize overlapping full and incremental scans for the same
            // versions. Limit the lock and the decoded composer.json data to one chunk.
            $created += DB::transaction(function () use ($versionUuids, $package): array {
                // Lock by primary key only. Filtering on the package makes MySQL lock
                // all its versions and the gaps between them, in the order of
                // whichever index it picks, which deadlocks with syncs and other scans.
                $versions = PackageVersion::query()
                    ->select(['uuid', 'normalized_version', 'composer_json', 'pending_scan_uuid'])
                    ->whereKey($versionUuids)
                    ->orderBy('uuid')
                    ->lockForUpdate()
                    ->get();

                if ($versions->isEmpty()) {
                    return [];
                }

                $counts = $this->matchChunk($package->name, $versions);
                $pending = $versions->pluck('pending_scan_uuid')->filter();
                if ($pending->isNotEmpty()) {
                    // Acknowledging a scan must not invalidate Composer metadata.
                    DB::table('package_versions')
                        ->whereIn('uuid', $versions->modelKeys())
                        ->whereIn('pending_scan_uuid', $pending)
                        ->update(['pending_scan_uuid' => null]);
                }

                return $counts;
            }, 3);
        }

        return $created;
    }

    /**
     * @param  Collection<int, PackageVersion>  $versions
     * @return array<string, int>
     */
    private function matchChunk(string $packageName, Collection $versions): array
    {
        $packageName = strtolower($packageName);
        $names = [$packageName => true];
        $requirements = [];
        foreach ($versions as $version) {
            $json = $version->composer_json;
            $production = $json['require'] ?? [];
            foreach ($production + ($json['require-dev'] ?? []) as $name => $constraint) {
                if (is_string($name) && str_contains($name, '/')) {
                    $names[strtolower($name)] = true;
                    $requirements[$version->uuid][$name] = [
                        $constraint === 'self.version' ? $version->normalized_version : ($constraint ?: '*'),
                        ! isset($production[$name]),
                    ];
                }
            }
        }

        // Use the ordinary index for case-insensitive MySQL collations and
        // the expression index on SQLite and PostgreSQL.
        $connection = (new SecurityAdvisory)->getConnection();
        $column = in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)
            && str_ends_with((string) $connection->getConfig('collation'), '_ci')
            ? 'package_name'
            : DB::raw('LOWER(package_name)');

        $advisories = [];
        foreach (array_chunk(array_keys($names), 500) as $chunk) {
            foreach (SecurityAdvisory::whereIn($column, $chunk)->get(['uuid', 'package_name', 'affected_versions']) as $advisory) {
                $advisories[strtolower($advisory->package_name)][] = $advisory;
            }
        }

        $existing = SecurityAdvisoryMatch::whereIn('package_version_uuid', $versions->pluck('uuid'))
            ->get(['uuid', 'package_version_uuid', 'security_advisory_uuid', 'match_type', 'dependency_name', 'exposure', 'fixed_in', 'notified_at']);

        // Older scans may have stored more than one spelling. Preserve a
        // notified row when deduplicating so the same finding is not sent again.
        $byKey = [];
        $staleIds = [];
        foreach ($existing as $match) {
            $key = $this->matchKey($match->package_version_uuid, $match->security_advisory_uuid, $match->match_type, $match->dependency_name);
            $staleIds[$match->uuid] = true;
            if (! isset($byKey[$key]) || $match->notified_at !== null) {
                $byKey[$key] = $match;
            }
        }

        $created = [];
        $rows = [];
        $now = now();
        foreach ($versions as $version) {
            $matches = [];
            foreach ($advisories[$packageName] ?? [] as $advisory) {
                if ($this->versionSatisfiesConstraint($version->normalized_version, $advisory->affected_versions)) {
                    $key = $this->matchKey($version->uuid, $advisory->uuid, AdvisoryMatchType::Direct, null);
                    $matches[$key] = [$advisory->uuid, AdvisoryMatchType::Direct, null, ...$this->assess($version->normalized_version, $advisory, $advisories[$packageName], isDirect: true)];
                }
            }

            foreach ($requirements[$version->uuid] ?? [] as $name => [$constraint, $isDevelopment]) {
                foreach ($advisories[strtolower($name)] ?? [] as $advisory) {
                    if ($this->constraintsIntersect($constraint, $advisory->affected_versions)) {
                        $key = $this->matchKey($version->uuid, $advisory->uuid, AdvisoryMatchType::Dependency, $name);
                        [$exposure, $fixedIn] = $this->assess($constraint, $advisory, $advisories[strtolower($name)]);
                        $matches[$key] ??= [$advisory->uuid, AdvisoryMatchType::Dependency, $name, $isDevelopment ? AdvisoryExposure::Development : $exposure, $fixedIn];
                    }
                }
            }

            foreach ($matches as $key => [$advisoryUuid, $type, $dependency, $exposure, $fixedIn]) {
                // Surviving rows keep their notification timestamps.
                if (isset($byKey[$key])) {
                    $byKey[$key]->update(['exposure' => $exposure, 'fixed_in' => $fixedIn]);
                    unset($staleIds[$byKey[$key]->uuid]);

                    continue;
                }

                $rows[] = [
                    'uuid' => (string) Str::uuid(),
                    'package_version_uuid' => $version->uuid,
                    'security_advisory_uuid' => $advisoryUuid,
                    'match_type' => $type->value,
                    'dependency_name' => $dependency,
                    'exposure' => $exposure->value,
                    'fixed_in' => $fixedIn,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $created[$version->uuid] = ($created[$version->uuid] ?? 0) + 1;
            }
        }

        foreach (array_chunk($rows, 100) as $batch) {
            SecurityAdvisoryMatch::query()->insert($batch);
        }

        foreach (array_chunk(array_keys($staleIds), 500) as $stale) {
            SecurityAdvisoryMatch::whereIn('uuid', $stale)->delete();
        }

        return $created;
    }

    /**
     * Each advisory is judged on its own, but a version that needs action is
     * only helped by one that none of the package's advisories affect.
     *
     * @param  array<int, SecurityAdvisory>  $advisories  Every advisory for the same package
     * @return array{0: AdvisoryExposure, 1: string|null}
     */
    private function assess(string $constraint, SecurityAdvisory $advisory, array $advisories, bool $isDirect = false): array
    {
        try {
            $versionExposureData = $this->assessOnce($constraint, $advisory->uuid, [$advisory]);
            $isAvoidable = $versionExposureData->isAvoidable && ! $isDirect;

            if (! $isAvoidable) {
                $versionExposureData = $this->assessOnce($constraint, strtolower($advisory->package_name), $advisories);
            }
        } catch (\Throwable) {
            // Without knowing better, err on the side of caution.
            return [AdvisoryExposure::Affected, null];
        }

        return [
            $isAvoidable ? AdvisoryExposure::Avoidable : AdvisoryExposure::Affected,
            implode(', ', $versionExposureData->fixedVersions) ?: null,
        ];
    }

    /**
     * Versions of a package mostly repeat the same constraints.
     *
     * @param  array<int, SecurityAdvisory>  $advisories
     */
    private function assessOnce(string $constraint, string $subject, array $advisories): VersionExposureData
    {
        return $this->assessments["{$subject}:{$constraint}"] ??= $this->assessVersionExposureAction
            ->handle($constraint, array_column($advisories, 'affected_versions'));
    }

    private function matchKey(string $version, string $advisory, AdvisoryMatchType $type, ?string $dependency): string
    {
        return "{$version}:{$advisory}:{$type->value}:".strtolower($dependency ?? '');
    }

    protected function versionSatisfiesConstraint(string $version, string $constraint): bool
    {
        try {
            return Semver::satisfies($version, $constraint);
        } catch (\Throwable $e) {
            Log::debug('Failed to check version constraint', [
                'version' => $version,
                'constraint' => $constraint,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Check whether two version constraints could overlap.
     * E.g. "^11.0" and ">=5.5,<7.23.2" do not intersect.
     */
    protected function constraintsIntersect(string $requiredConstraint, string $affectedVersions): bool
    {
        try {
            $parser = new VersionParser;
            $required = $parser->parseConstraints($requiredConstraint);
            $affected = $parser->parseConstraints($affectedVersions);

            return $required->matches($affected);
        } catch (\Throwable $e) {
            // If we can't parse, err on the side of caution and flag it
            return true;
        }
    }
}
