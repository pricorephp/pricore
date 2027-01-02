<?php

namespace App\Domains\Repository\Contracts\Data;

use App\Domains\Repository\Contracts\Enums\RepositorySyncStatus;
use App\Models\Repository;
use Carbon\CarbonInterface;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class RepositoryData extends Data
{
    public function __construct(
        public string $uuid,
        public string $name,
        public string $provider,
        public string $providerLabel,
        public string $repoIdentifier,
        public ?string $url,
        public ?RepositorySyncStatus $syncStatus,
        public ?string $syncStatusLabel,
        public ?CarbonInterface $lastSyncedAt,
        public int $packagesCount,
        /** @var array<int, string>|null */
        public ?array $packagePaths,
        public ?string $tagFormat,
        public bool $supportsWebhooks,
        public bool $supportsAutomaticWebhooks,
        public bool $webhookActive,
        public ?string $webhookUrl,
        public ?string $webhookSecret,
    ) {}

    public static function fromModel(Repository $repository, bool $includeWebhookSecret = false): self
    {
        $webhookActive = $repository->webhook_id !== null;

        return new self(
            uuid: $repository->uuid,
            name: $repository->name,
            provider: $repository->provider->value,
            providerLabel: $repository->provider->label(),
            repoIdentifier: $repository->publicIdentifier(),
            url: $repository->provider->repositoryUrl($repository->publicIdentifier(), $repository->custom_base_url),
            syncStatus: $repository->sync_status,
            syncStatusLabel: $repository->sync_status?->label(),
            lastSyncedAt: $repository->last_synced_at,
            packagesCount: $repository->packages_count ?? 0,
            packagePaths: $repository->package_paths,
            tagFormat: $repository->tag_format,
            supportsWebhooks: $repository->provider->supportsWebhooks(),
            supportsAutomaticWebhooks: $repository->provider->supportsAutomaticWebhooks(),
            webhookActive: $webhookActive,
            webhookUrl: $webhookActive && $repository->provider->supportsWebhooks()
                ? route($repository->provider->webhookRouteName(), $repository->uuid)
                : null,
            webhookSecret: $includeWebhookSecret && $webhookActive && ! $repository->provider->supportsAutomaticWebhooks()
                ? $repository->webhook_secret
                : null,
        );
    }
}
