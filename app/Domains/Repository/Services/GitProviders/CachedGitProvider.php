<?php

namespace App\Domains\Repository\Services\GitProviders;

use App\Domains\Repository\Contracts\Data\CommitData;
use App\Domains\Repository\Contracts\Data\RefData;
use App\Domains\Repository\Contracts\Interfaces\GitProviderInterface;
use App\Domains\Repository\Exceptions\GitProviderException;
use App\Domains\Repository\Services\Archive\ZipSubtreeExtractor;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;

class CachedGitProvider implements GitProviderInterface
{
    private GitBatchReader|false|null $reader = null;

    public function __construct(
        protected string $clonePath,
        protected string $repositoryIdentifier,
    ) {}

    public function getTags(): array
    {
        throw new GitProviderException('CachedGitProvider does not support getTags. Use GenericGitProvider for collection.');
    }

    public function getBranches(): array
    {
        throw new GitProviderException('CachedGitProvider does not support getBranches. Use GenericGitProvider for collection.');
    }

    public function getFileContent(string $ref, string $path): ?string
    {
        if (! $this->isUsableRef($ref)) {
            return null;
        }

        $this->ensureRepositoryAccess();

        if ($this->reader !== false) {
            try {
                $this->reader ??= new GitBatchReader($this->clonePath);
                $contents = $this->reader->read("{$ref}:{$path}");

                if ($contents !== false) {
                    if ($contents === null) {
                        $this->ensureRefResolves($ref);
                    }

                    return $contents;
                }
            } catch (ProcessException) {
                // Retry this read and the rest of the job with individual commands.
            }

            $this->reader = false;
        }

        $result = $this->git(['show', "{$ref}:{$path}"]);

        if ($result->failed()) {
            $this->ensureRefResolves($ref);

            return null;
        }

        return $result->output();
    }

    public function resolveBranch(?string $branch = null): RefData
    {
        throw new GitProviderException('CachedGitProvider does not support resolveBranch. Use GenericGitProvider for collection.');
    }

    /**
     * @return array<int, string>
     */
    public function findFiles(string $commit, string $name): array
    {
        $this->ensureRefResolves($commit);

        $paths = explode("\0", $this->git(['ls-tree', '-r', '-z', '--name-only', $commit])->output());

        return array_values(array_filter($paths, fn (string $path) => basename($path) === $name));
    }

    public function getLastCommit(string $commit, string $path): ?CommitData
    {
        $this->ensureRefResolves($commit);

        [$sha, $committedAt] = explode(' ', trim($this->git(['log', '-1', '--format=%H %cI', $commit, '--', $path])->output())) + ['', ''];

        return $sha === '' ? null : new CommitData($sha, CarbonImmutable::parse($committedAt)->setTimezone(config('app.timezone')));
    }

    public function ensureRepositoryAccess(): void
    {
        if (! is_dir($this->clonePath)) {
            throw new GitProviderException('The repository clone is missing.');
        }
    }

    public function getRepositoryIdentifier(): string
    {
        return $this->repositoryIdentifier;
    }

    public function getRepositoryUrl(): string
    {
        return $this->repositoryIdentifier;
    }

    public function createWebhook(string $url, string $secret): array
    {
        throw new GitProviderException('CachedGitProvider does not support webhooks.');
    }

    public function deleteWebhook(int|string $hookId): void
    {
        throw new GitProviderException('CachedGitProvider does not support webhooks.');
    }

    /**
     * @return array<int, array{name: string, type: 'dir'|'file'}>
     */
    public function listDirectory(string $ref, string $path): array
    {
        if (! $this->isUsableRef($ref)) {
            return [];
        }

        $path = trim($path, '/');

        $result = $this->git(['ls-tree', '-z', $path === '' ? $ref : "{$ref}:{$path}"]);

        if ($result->failed()) {
            $this->ensureRefResolves($ref);

            return [];
        }

        $entries = [];

        // Each record reads "<mode> <type> <object>\t<name>", NUL-terminated
        foreach (explode("\0", $result->output()) as $record) {
            $tab = strpos($record, "\t");

            if ($tab === false) {
                continue;
            }

            $type = explode(' ', substr($record, 0, $tab))[1] ?? '';

            $entries[] = [
                'name' => substr($record, $tab + 1),
                'type' => $type === 'tree' ? 'dir' : 'file',
            ];
        }

        return $entries;
    }

    public function downloadArchive(string $ref, string $outputPath, ?string $path = null): bool
    {
        if (! $this->isUsableRef($ref)) {
            return false;
        }

        $path = trim((string) $path, '/');

        $command = ['git', 'archive', '--format=zip', "--output={$outputPath}"];

        if ($path === '') {
            $command[] = $ref;
        } else {
            // "<ref>:<path>" names the subdirectory's tree, so the archive is rooted there
            $command[] = '--prefix='.ZipSubtreeExtractor::prefixFor($path, $ref).'/';
            $command[] = "{$ref}:{$path}";
        }

        $result = Process::path($this->clonePath)
            ->env(['GIT_TERMINAL_PROMPT' => '0'])
            ->run($command);

        return $result->successful() && file_exists($outputPath);
    }

    /**
     * A failed read means "not there" only when the ref itself resolves. A missing
     * clone, an unknown ref or git failing outright must not pass for a removed
     * package, since the sync deletes versions whose composer.json is gone.
     */
    public function ensureRefResolves(string $ref): void
    {
        $result = $this->git(['rev-parse', '--verify', '--quiet', "{$ref}^{commit}"]);

        if ($result->failed()) {
            throw new GitProviderException("Unable to read {$ref} from the repository clone: ".trim($result->errorOutput()));
        }
    }

    /**
     * @param  array<int, string>  $arguments
     */
    protected function git(array $arguments): ProcessResult
    {
        if (! is_dir($this->clonePath)) {
            throw new GitProviderException('The repository clone is missing.');
        }

        return Process::path($this->clonePath)
            ->env(['GIT_TERMINAL_PROMPT' => '0'])
            ->run(['git', ...$arguments]);
    }

    /**
     * None of `git show`, `git ls-tree` or `git archive` take a `--` separator before a revision,
     * so a ref from a remote that begins with a dash would be read as an option.
     */
    protected function isUsableRef(string $ref): bool
    {
        return $ref !== '' && ! str_starts_with($ref, '-');
    }
}
