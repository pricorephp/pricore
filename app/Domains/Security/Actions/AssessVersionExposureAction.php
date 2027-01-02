<?php

namespace App\Domains\Security\Actions;

use App\Domains\Security\Contracts\Data\VersionExposureData;
use Composer\Semver\Comparator;
use Composer\Semver\Constraint\Constraint;
use Composer\Semver\Constraint\ConstraintInterface;
use Composer\Semver\Constraint\MultiConstraint;
use Composer\Semver\Interval;
use Composer\Semver\Intervals;
use Composer\Semver\VersionParser;

class AssessVersionExposureAction
{
    /**
     * Determine whether a constraint allows versions past the affected ones,
     * and which versions are fixed. Advisories only name affected versions: a
     * range that ends before a version ("<1.2.3") tells which one has the fix,
     * but one that ends with a version ("<=1.2.3") does not, and in rare cases
     * no later version was ever released.
     *
     * @param  array<int, string>  $affectedVersions  Of one or more advisories for the package
     *
     * @throws \UnexpectedValueException when a constraint can't be parsed
     */
    public function handle(string|ConstraintInterface $constraint, array $affectedVersions): VersionExposureData
    {
        $versionParser = new VersionParser;
        $allowed = is_string($constraint) ? $versionParser->parseConstraints($constraint) : $constraint;
        ['numeric' => $allowedRanges, 'branches' => $allowedBranches] = Intervals::get($allowed);
        ['numeric' => $affectedRanges, 'branches' => $affectedBranches] = Intervals::get(MultiConstraint::create(
            array_map($versionParser->parseConstraints(...), $affectedVersions),
            false,
        ));

        $fixes = [];
        $isAvoidable = $allowedRanges !== [] || $this->allowsOtherBranch($allowedBranches, $affectedBranches);

        foreach ($affectedRanges as $index => $range) {
            $isAllowed = Intervals::haveIntersections($allowed, $this->toConstraint($range));
            $hasEnd = $range->getEnd()->getVersion() !== Interval::untilPositiveInfinity()->getVersion();
            $allowsLater = $hasEnd && Intervals::haveIntersections($allowed, $this->after($range, $affectedRanges[$index + 1] ?? null));

            if ($hasEnd && $range->getEnd()->getOperator() === '<') {
                // Range ends have a "-dev" suffix that the released version lacks.
                $fix = preg_replace('/-dev$/', '', $range->getEnd()->getVersion()) ?? $range->getEnd()->getVersion();

                $fixes[] = [
                    'version' => $this->displayVersion($fix),
                    // "^1.0 || ^3.0" allows versions past "<2.0", but not 2.0 itself.
                    'isAllowed' => $isAllowed && $allowed->matches(new Constraint('==', $fix)),
                ];
            }

            // Composer installs the newest version, so the last range decides.
            if ($isAllowed) {
                $isAvoidable = $allowsLater || $this->allowsLaterReleaseLine($allowedRanges, $range);
            }
        }

        $allowedFixes = array_column(array_filter($fixes, fn (array $fix) => $fix['isAllowed']), 'version');

        return new VersionExposureData(
            isAvoidable: $isAvoidable,
            fixedVersions: $isAvoidable ? $allowedFixes : $this->nextFix($fixes, $allowedRanges),
        );
    }

    /**
     * @param  array{names: array<int, string>, exclude: bool}  $allowedBranches
     * @param  array{names: array<int, string>, exclude: bool}  $affectedBranches
     */
    private function allowsOtherBranch(array $allowedBranches, array $affectedBranches): bool
    {
        if ($allowedBranches['exclude']) {
            return true;
        }

        $affectedNames = $affectedBranches['exclude']
            ? array_diff($allowedBranches['names'], $affectedBranches['names'])
            : $affectedBranches['names'];

        return array_diff($allowedBranches['names'], $affectedNames) !== [];
    }

    /**
     * A constraint that names a release line past the affected versions, such
     * as "^1.0 || ^3.0", implies that it exists.
     *
     * @param  array<int, Interval>  $allowedRanges
     */
    private function allowsLaterReleaseLine(array $allowedRanges, Interval $affectedRange): bool
    {
        $lastStart = end($allowedRanges) ?: null;

        return $lastStart !== null
            && Comparator::greaterThan($lastStart->getStart()->getVersion(), $affectedRange->getEnd()->getVersion());
    }

    /**
     * @param  array<int, array{version: string, isAllowed: bool}>  $fixes
     * @param  array<int, Interval>  $allowedRanges
     * @return array<int, string>
     */
    private function nextFix(array $fixes, array $allowedRanges): array
    {
        $lastRange = end($allowedRanges);

        if (! $lastRange) {
            return [];
        }

        $versionParser = new VersionParser;

        foreach ($fixes as $fix) {
            if (Comparator::greaterThan($versionParser->normalize($fix['version']), $lastRange->getStart()->getVersion())) {
                return [$fix['version']];
            }
        }

        return [];
    }

    private function toConstraint(Interval $range): ConstraintInterface
    {
        return MultiConstraint::create([$range->getStart(), $range->getEnd()]);
    }

    /**
     * The versions from the end of an affected range up to the next one.
     */
    private function after(Interval $range, ?Interval $next): ConstraintInterface
    {
        $start = new Constraint($range->getEnd()->getOperator() === '<' ? '>=' : '>', $range->getEnd()->getVersion());

        return $next === null ? $start : MultiConstraint::create([
            $start,
            new Constraint($next->getStart()->getOperator() === '>' ? '<=' : '<', $next->getStart()->getVersion()),
        ]);
    }

    /**
     * Normalized versions have four parts.
     */
    private function displayVersion(string $version): string
    {
        return preg_replace('/^(\d+\.\d+\.\d+)\.0(?=$|-)/', '$1', $version) ?? $version;
    }
}
