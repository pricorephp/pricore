<?php

namespace App\Domains\Project\Actions;

use App\Domains\Project\Contracts\Data\LockedPackageData;
use App\Domains\Project\Exceptions\InvalidLockFileException;
use Composer\Semver\VersionParser;
use Illuminate\Support\Str;
use UnexpectedValueException;

class ParseLockFileAction
{
    /**
     * @return array<string, LockedPackageData> By package name
     *
     * @throws InvalidLockFileException
     */
    public function handle(string $lockFile, ?string $composerJson): array
    {
        $lock = $this->decode($lockFile, 'composer.lock');
        $root = $composerJson === null ? [] : $this->decode($composerJson, 'composer.json');

        if (! is_array($lock['packages'] ?? null)) {
            throw new InvalidLockFileException('composer.lock has no list of packages.');
        }

        $installed = [];
        foreach (['packages', 'packages-dev'] as $section) {
            foreach ((array) ($lock[$section] ?? []) as $package) {
                if (is_array($package) && is_string($package['name'] ?? null) && is_string($package['version'] ?? null)) {
                    $installed[strtolower($package['name'])] ??= $package + ['is_dev' => $section === 'packages-dev'];
                }
            }
        }

        $providers = $this->replacedNames($installed);
        $required = $this->constraints($root['require'] ?? null);
        $rootConstraints = [...$this->constraints($root['require-dev'] ?? null), ...$required];
        $requirements = array_map(fn (array $package) => $this->requirements($package, $installed, $providers), $installed);
        $dependencyPaths = $this->dependencyPaths($requirements, array_keys(array_intersect_key($installed, $rootConstraints)));

        $versionParser = new VersionParser;
        $packages = [];
        foreach ($installed as $name => $package) {
            $abandoned = $package['abandoned'] ?? false;

            $packages[$name] = new LockedPackageData(
                name: $name,
                version: Str::limit($package['version'], 250, ''),
                normalizedVersion: Str::limit($this->normalize($versionParser, $package['version']), 250, ''),
                isDev: $package['is_dev'],
                rootConstraint: $rootConstraints[$name] ?? null,
                isRootDev: isset($rootConstraints[$name]) && ! isset($required[$name]),
                dependencyPath: $dependencyPaths[$name] ?? [],
                requirements: $requirements[$name],
                abandoned: $abandoned ? Str::limit(is_string($abandoned) ? $abandoned : '', 250, '') : null,
            );
        }

        return $packages;
    }

    /**
     * @return array<mixed>
     */
    private function decode(string $json, string $file): array
    {
        $data = json_decode($json, true);

        if (! is_array($data)) {
            throw new InvalidLockFileException("{$file} is not valid JSON. It may contain merge conflict markers.");
        }

        return $data;
    }

    /**
     * Platform requirements, such as php and ext-json, have no slash.
     *
     * @return array<string, string>
     */
    private function constraints(mixed $requirements): array
    {
        $constraints = [];
        foreach (is_array($requirements) ? $requirements : [] as $name => $constraint) {
            if (is_string($name) && is_string($constraint) && str_contains($name, '/')) {
                $constraints[strtolower($name)] = $constraint;
            }
        }

        return $constraints;
    }

    /**
     * A package like laravel/framework replaces others at its own version, so
     * what is required of those holds it back too.
     *
     * @param  array<string, array<string, mixed>>  $installed
     * @return array<string, string> The package that replaces each name
     */
    private function replacedNames(array $installed): array
    {
        $providers = [];
        foreach ($installed as $name => $package) {
            foreach ($this->constraints($package['replace'] ?? null) as $replaced => $constraint) {
                if ($constraint === 'self.version') {
                    $providers[$replaced] = $name;
                }
            }
        }

        return $providers;
    }

    /**
     * @param  array<string, mixed>  $package
     * @param  array<string, array<string, mixed>>  $installed
     * @param  array<string, string>  $providers
     * @return array<int, array{name: string, constraint: string, as?: string}>
     */
    private function requirements(array $package, array $installed, array $providers): array
    {
        $requirements = [];
        foreach ($this->constraints($package['require'] ?? null) as $name => $constraint) {
            $target = isset($installed[$name]) ? $name : ($providers[$name] ?? null);

            if ($target === null || $target === strtolower($package['name'])) {
                continue;
            }

            $requirements[] = [
                'name' => $target,
                'constraint' => $constraint === 'self.version' ? $package['version'] : $constraint,
                ...($target === $name ? [] : ['as' => $name]),
            ];
        }

        return $requirements;
    }

    /**
     * The shortest way from the project to each package, breadth first.
     *
     * @param  array<string, array<int, array{name: string, constraint: string, as?: string}>>  $requirements
     * @param  array<int, string>  $direct
     * @return array<string, array<int, string>>
     */
    private function dependencyPaths(array $requirements, array $direct): array
    {
        $paths = array_fill_keys($direct, []);

        for ($queue = $direct; $queue !== [];) {
            $name = array_shift($queue);

            foreach ($requirements[$name] as $requirement) {
                if (! isset($paths[$requirement['name']])) {
                    $paths[$requirement['name']] = [...$paths[$name], $name];
                    $queue[] = $requirement['name'];
                }
            }
        }

        return $paths;
    }

    private function normalize(VersionParser $versionParser, string $version): string
    {
        try {
            return $versionParser->normalize($version);
        } catch (UnexpectedValueException) {
            return $version;
        }
    }
}
