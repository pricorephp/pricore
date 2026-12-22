<?php

namespace App\Domains\Project\Actions;

use App\Domains\Project\Contracts\Data\PackageResolutionData;
use App\Domains\Project\Contracts\Enums\PackageResolution;
use App\Domains\Security\Actions\AssessVersionExposureAction;
use Composer\Semver\Comparator;
use Composer\Semver\Constraint\Constraint;
use Composer\Semver\Constraint\ConstraintInterface;
use Composer\Semver\Constraint\MatchAllConstraint;
use Composer\Semver\Constraint\MultiConstraint;
use Composer\Semver\VersionParser;
use Throwable;

class ResolveVulnerablePackageAction
{
    /** The name of the project itself among the blockers. */
    public const string ROOT = '';

    public function __construct(
        protected AssessVersionExposureAction $assessVersionExposureAction,
    ) {}

    /**
     * Tell whether Composer can update an installed package to a version that
     * is not affected, judging by what everything else installed requires.
     *
     * @param  array<int, string>  $affectedVersions  Of every advisory for the package
     * @param  array<int, array{name: string, constraint: string, as?: string}>  $requirers  What requires the package, including the project itself as ROOT
     */
    public function handle(string $normalizedVersion, array $affectedVersions, array $requirers): PackageResolutionData
    {
        if (str_starts_with($normalizedVersion, 'dev-')) {
            return new PackageResolutionData(PackageResolution::Unknown);
        }

        try {
            return $this->resolve($normalizedVersion, $affectedVersions, $requirers);
        } catch (Throwable) {
            // An unreadable constraint; say nothing rather than something wrong.
            return new PackageResolutionData(PackageResolution::Unknown);
        }
    }

    /**
     * @param  array<int, string>  $affectedVersions
     * @param  array<int, array{name: string, constraint: string, as?: string}>  $requirers
     */
    private function resolve(string $version, array $affectedVersions, array $requirers): PackageResolutionData
    {
        $versionParser = new VersionParser;
        $constraints = array_map(fn (array $requirer) => $versionParser->parseConstraints($requirer['constraint']), $requirers);
        $allowed = $this->assessVersionExposureAction->handle($this->all($constraints), $affectedVersions);

        if ($allowed->isAvoidable) {
            return new PackageResolutionData(PackageResolution::Update, $this->firstAfter($version, $allowed->fixedVersions));
        }

        $fixedIn = $this->firstAfter(
            $version,
            $this->assessVersionExposureAction->handle(new Constraint('>=', $version), $affectedVersions)->fixedVersions,
        );

        if ($fixedIn === null) {
            return new PackageResolutionData(PackageResolution::NoFix);
        }

        $blockers = $this->blockers($requirers, $constraints, $affectedVersions);

        return new PackageResolutionData(
            array_column($blockers, 'name') === [self::ROOT] ? PackageResolution::RaiseConstraint : PackageResolution::Blocked,
            $fixedIn,
            $blockers,
        );
    }

    /**
     * What allows only affected versions by itself, or else what does so
     * together with the rest.
     *
     * @param  array<int, array{name: string, constraint: string, as?: string}>  $requirers
     * @param  array<int, ConstraintInterface>  $constraints
     * @param  array<int, string>  $affectedVersions
     * @return array<int, array{name: string, constraint: string, as?: string}>
     */
    private function blockers(array $requirers, array $constraints, array $affectedVersions): array
    {
        $isAvoidable = fn (array $constraints) => $this->assessVersionExposureAction->handle($this->all($constraints), $affectedVersions)->isAvoidable;

        $blockers = array_filter($requirers, fn (int $index) => ! $isAvoidable([$constraints[$index]]), ARRAY_FILTER_USE_KEY)
            ?: array_filter($requirers, fn (int $index) => $isAvoidable(array_diff_key($constraints, [$index => true])), ARRAY_FILTER_USE_KEY)
            ?: $requirers;

        // One package may require the same thing under several names.
        return collect($blockers)->unique('name')->values()->all();
    }

    /**
     * @param  array<int, ConstraintInterface>  $constraints
     */
    private function all(array $constraints): ConstraintInterface
    {
        return $constraints === [] ? new MatchAllConstraint : MultiConstraint::create(array_values($constraints));
    }

    /**
     * @param  array<int, string>  $versions
     */
    private function firstAfter(string $version, array $versions): ?string
    {
        $versionParser = new VersionParser;
        $later = array_filter($versions, fn (string $candidate) => Comparator::greaterThan($versionParser->normalize($candidate), $version));
        usort($later, fn (string $a, string $b) => version_compare($versionParser->normalize($a), $versionParser->normalize($b)));

        return $later[0] ?? null;
    }
}
