<?php

namespace App\Domains\Repository\Actions;

use App\Domains\Package\Actions\BuildVisiblePackagesConstraintAction;
use App\Domains\Repository\Contracts\Data\RecentSyncData;
use App\Domains\Repository\Contracts\Data\RepositoryHealthData;
use App\Domains\Repository\Contracts\Enums\RepositorySyncStatus;
use App\Models\AccessToken;
use App\Models\Organization;
use App\Models\Repository;
use App\Models\RepositorySyncLog;
use App\Models\User;
use Illuminate\Support\Collection;

class BuildRepositoryHealthAction
{
    public const int REPOSITORY_LIMIT = 6;

    public const int RECENT_SYNCS_LIMIT = 10;

    public function __construct(
        protected BuildVisiblePackagesConstraintAction $buildVisiblePackagesConstraintAction,
    ) {}

    /**
     * @return Collection<int, RepositoryHealthData>
     */
    public function handle(Organization $organization, User|AccessToken|null $actor): Collection
    {
        $repositories = $organization->repositories()
            ->select(['uuid', 'name', 'provider', 'repo_identifier', 'sync_status', 'last_synced_at'])
            ->withCount(['packages' => $this->buildVisiblePackagesConstraintAction->handle($actor, $organization)])
            ->orderByRaw('CASE sync_status WHEN ? THEN 0 WHEN ? THEN 2 ELSE 1 END', [
                RepositorySyncStatus::Failed->value, RepositorySyncStatus::Ok->value,
            ])
            ->orderByRaw('last_synced_at IS NULL')
            ->orderByDesc('last_synced_at')
            ->orderBy('name')
            ->orderBy('uuid')
            ->limit(static::REPOSITORY_LIMIT)
            ->get();

        $recentSyncs = $this->recentSyncsByRepository($repositories->pluck('uuid')->all());

        return $repositories
            ->map(fn (Repository $repository) => new RepositoryHealthData(
                uuid: $repository->uuid,
                name: $repository->name,
                provider: $repository->provider->value,
                repoIdentifier: $repository->publicIdentifier(),
                syncStatus: $repository->sync_status,
                syncStatusLabel: $repository->sync_status?->label(),
                lastSyncedAt: $repository->last_synced_at,
                packagesCount: $repository->packages_count ?? 0,
                recentSyncs: $recentSyncs->get($repository->uuid, collect())->values()->all(),
            ));
    }

    /**
     * @param  array<int, string>  $repositoryUuids
     * @return Collection<string, Collection<int, RecentSyncData>>
     */
    protected function recentSyncsByRepository(array $repositoryUuids): Collection
    {
        if ($repositoryUuids === []) {
            return collect();
        }

        $ranked = RepositorySyncLog::query()
            ->select(['uuid', 'repository_uuid', 'status', 'started_at'])
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY repository_uuid ORDER BY started_at DESC) as sync_rank')
            ->whereIn('repository_uuid', $repositoryUuids);

        /** @var Collection<string, Collection<int, RecentSyncData>> $recentSyncs */
        $recentSyncs = RepositorySyncLog::query()
            ->fromSub($ranked, 'repository_sync_logs')
            ->where('sync_rank', '<=', static::RECENT_SYNCS_LIMIT)
            ->orderBy('started_at', 'desc')
            ->get()
            ->groupBy('repository_uuid')
            ->map(fn (Collection $syncLogs) => $syncLogs->map(fn (RepositorySyncLog $syncLog) => new RecentSyncData(
                uuid: $syncLog->uuid,
                status: $syncLog->status,
                statusLabel: $syncLog->status->label(),
                startedAt: $syncLog->started_at,
            )));

        return $recentSyncs;
    }
}
