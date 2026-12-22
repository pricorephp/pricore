<?php

namespace App\Domains\Repository\Contracts\Interfaces;

use App\Domains\Repository\Contracts\Data\CommitData;
use App\Domains\Repository\Contracts\Data\RefData;
use App\Domains\Repository\Exceptions\GitProviderException;

interface GitProviderInterface
{
    /**
     * @return array<int, array{name: string, commit: string}>
     */
    public function getTags(): array;

    /**
     * @return array<int, array{name: string, commit: string}>
     */
    public function getBranches(): array;

    public function getFileContent(string $ref, string $path): ?string;

    /**
     * Throws when the repository cannot be read, with a message saying how to fix it.
     *
     * @throws GitProviderException
     */
    public function ensureRepositoryAccess(): void;

    /**
     * Throws when $ref (a commit SHA or ref name) cannot be read. A provider answers
     * a file request with "not found" too when access to the repository was lost,
     * so only a readable ref proves a missing file was removed.
     *
     * @throws GitProviderException
     */
    public function ensureRefResolves(string $ref): void;

    public function getRepositoryIdentifier(): string;

    public function getRepositoryUrl(): string;

    /**
     * @return array{id: int|string}
     */
    public function createWebhook(string $url, string $secret): array;

    public function deleteWebhook(int|string $hookId): void;

    /**
     * Archive the repository at $ref, or only the subdirectory $path within it.
     * A subdirectory archive is re-rooted so the package sits at the top level.
     */
    public function downloadArchive(string $ref, string $outputPath, ?string $path = null): bool;

    /**
     * Immediate children of the directory $path at $ref. A missing directory yields an empty list.
     *
     * @return array<int, array{name: string, type: 'dir'|'file'}>
     */
    public function listDirectory(string $ref, string $path): array;

    /**
     * The branch and the commit it points to, or the default branch without a name.
     *
     * @throws GitProviderException when the branch does not exist
     */
    public function resolveBranch(?string $branch = null): RefData;

    /**
     * Paths of the files called $name, in any directory at the commit $commit.
     * Providers limit how much of a very large repository they list.
     *
     * @return array<int, string>
     */
    public function findFiles(string $commit, string $name): array;

    /**
     * The last commit up to $commit that changed $path.
     */
    public function getLastCommit(string $commit, string $path): ?CommitData;
}
