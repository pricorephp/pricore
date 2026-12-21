<?php

namespace App\Domains\Security\Actions;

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

    /**
     * @return array<string, int> New matches per version with at least one new match.
     */
    public function handle(Package $package, bool $pendingOnly = false, ?string $versionUuid = null): array
    {
        $query = $package->versions()
            ->select(['uuid', 'normalized_version', 'composer_json', 'pending_scan_uuid'])
            ->orderBy('uuid');

        if ($pendingOnly) {
            $query->whereNotNull('pending_scan_uuid');
        }

        if ($versionUuid !== null) {
            $query->whereKey($versionUuid);
        }

        $created = [];
        $cursor = null;

        do {
            // Serialize overlapping full and incremental scans for the same
            // versions. Limit the lock and the decoded composer.json data to one chunk.
            [$cursor, $counts] = DB::transaction(function () use ($query, $package, $cursor): array {
                $versions = (clone $query)
                    ->when($cursor !== null, fn ($q) => $q->where('uuid', '>', $cursor))
                    ->limit(self::CHUNK_SIZE)
                    ->lockForUpdate()
                    ->get();

                if ($versions->isEmpty()) {
                    return [null, []];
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

                return [$versions->count() === self::CHUNK_SIZE ? $versions->last()->uuid : null, $counts];
            }, 3);

            $created += $counts;
        } while ($cursor !== null);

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
            $dependencies = array_merge($json['require'] ?? [], $json['require-dev'] ?? []);
            foreach ($dependencies as $name => $constraint) {
                if (is_string($name) && str_contains($name, '/')) {
                    $names[strtolower($name)] = true;
                    $requirements[$version->uuid][$name] = $constraint;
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
            ->get(['uuid', 'package_version_uuid', 'security_advisory_uuid', 'match_type', 'dependency_name', 'notified_at']);

        // Older scans may have stored more than one spelling. Preserve a
        // notified row when deduplicating so the same finding is not sent again.
        $byKey = [];
        $staleIds = [];
        foreach ($existing as $match) {
            $key = $this->matchKey($match->package_version_uuid, $match->security_advisory_uuid, $match->match_type, $match->dependency_name);
            $staleIds[$match->uuid] = true;
            if (! isset($byKey[$key]) || $match->notified_at !== null) {
                $byKey[$key] = $match->uuid;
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
                    $matches[$key] = [$advisory->uuid, AdvisoryMatchType::Direct, null];
                }
            }

            foreach ($requirements[$version->uuid] ?? [] as $name => $constraint) {
                foreach ($advisories[strtolower($name)] ?? [] as $advisory) {
                    if (! $constraint || $this->constraintsIntersect($constraint, $advisory->affected_versions)) {
                        $key = $this->matchKey($version->uuid, $advisory->uuid, AdvisoryMatchType::Dependency, $name);
                        $matches[$key] ??= [$advisory->uuid, AdvisoryMatchType::Dependency, $name];
                    }
                }
            }

            foreach ($matches as $key => [$advisoryUuid, $type, $dependency]) {
                // Leave surviving rows and their notification timestamps untouched.
                if (isset($byKey[$key])) {
                    unset($staleIds[$byKey[$key]]);

                    continue;
                }

                $rows[] = [
                    'uuid' => (string) Str::uuid(),
                    'package_version_uuid' => $version->uuid,
                    'security_advisory_uuid' => $advisoryUuid,
                    'match_type' => $type->value,
                    'dependency_name' => $dependency,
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
