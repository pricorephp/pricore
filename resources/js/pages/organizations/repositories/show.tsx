import { show } from '@/actions/App/Domains/Package/Http/Controllers/PackageController';
import { edit } from '@/actions/App/Domains/Repository/Http/Controllers/RepositoryController';
import SyncRepository from '@/actions/App/Domains/Repository/Http/Controllers/SyncRepositoryController';
import SyncWebhook from '@/actions/App/Domains/Repository/Http/Controllers/SyncWebhookController';
import { CopyButton } from '@/components/copy-button';
import { EmptyState } from '@/components/empty-state';
import GitProviderIcon, {
    getProviderColor,
} from '@/components/git-provider-icon';
import HeadingSmall from '@/components/heading-small';
import PackageCard from '@/components/package-card';
import { RelativeTime } from '@/components/relative-time';
import {
    StatusDot,
    statusTone,
    SyncHealthStrip,
} from '@/components/sync-status';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardList } from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { useOrganizationChannel } from '@/hooks/use-organization-channel';
import AppLayout from '@/layouts/app-layout';
import { createOrganizationBreadcrumb } from '@/lib/breadcrumbs';
import { cn } from '@/lib/utils';
import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    AlertCircle,
    CheckCircle2,
    EllipsisVertical,
    ExternalLink,
    FolderTree,
    History,
    Loader2,
    Package,
    PackageCheck,
    PackageMinus,
    PackagePlus,
    RefreshCw,
    Settings,
    Webhook,
} from 'lucide-react';
import { DateTime } from 'luxon';
import { useState } from 'react';

type OrganizationData =
    App.Domains.Organization.Contracts.Data.OrganizationData;
type RepositoryData = App.Domains.Repository.Contracts.Data.RepositoryData;
type PackageData = App.Domains.Package.Contracts.Data.PackageData;
type SyncLogData = App.Domains.Repository.Contracts.Data.SyncLogData;

interface RepositoryShowProps {
    organization: OrganizationData;
    repository: RepositoryData;
    packages: PackageData[];
    syncLogs: SyncLogData[];
    canManageRepository: boolean;
}

function Vital({
    label,
    children,
}: {
    label: string;
    children: React.ReactNode;
}) {
    return (
        <div className="px-6 py-4">
            <dt className="text-xs text-muted-foreground">{label}</dt>
            <dd className="mt-1 flex items-center gap-2 font-medium">
                {children}
            </dd>
        </div>
    );
}

function formatDuration(startedAt: string, completedAt: string | null): string {
    if (!completedAt) return 'In progress...';

    const start = DateTime.fromISO(startedAt);
    const end = DateTime.fromISO(completedAt);
    const duration = end.diff(start);

    if (duration.as('seconds') < 60) {
        return `${Math.round(duration.as('seconds'))}s`;
    }

    return `${Math.round(duration.as('minutes'))}m ${Math.round(duration.as('seconds') % 60)}s`;
}

export default function RepositoryShow({
    organization,
    repository,
    packages,
    syncLogs,
    canManageRepository,
}: RepositoryShowProps) {
    const { auth } = usePage<{
        auth: { organizations: OrganizationData[] };
    }>().props;

    useOrganizationChannel(organization.uuid, {
        page: 'repository',
        uuid: repository.uuid,
    });

    const [selectedLog, setSelectedLog] = useState<SyncLogData | null>(null);

    const syncNow = () =>
        router.post(SyncRepository.url([organization.slug, repository.uuid]));

    const breadcrumbs = [
        createOrganizationBreadcrumb(organization, auth.organizations),
        {
            title: 'Repositories',
            href: `/organizations/${organization.slug}/repositories`,
        },
        {
            title: repository.name,
            href: `/organizations/${organization.slug}/repositories/${repository.uuid}`,
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${repository.name} - ${organization.name}`} />

            <div className="mx-auto w-full max-w-7xl space-y-6 p-4 sm:p-6">
                <Card className="gap-0 py-0">
                    <div className="flex items-start justify-between gap-4 p-(--panel-padding)">
                        <div className="flex min-w-0 items-center gap-4">
                            <div className="flex size-12 shrink-0 items-center justify-center rounded-lg border bg-surface-inset">
                                <GitProviderIcon
                                    provider={repository.provider}
                                    className={cn(
                                        'size-6',
                                        getProviderColor(repository.provider),
                                    )}
                                />
                            </div>
                            <div className="min-w-0">
                                <h1 className="truncate text-xl font-semibold tracking-tight">
                                    {repository.name}
                                </h1>
                                {repository.url ? (
                                    <a
                                        href={repository.url}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        className="inline-flex max-w-full items-center gap-1.5 font-mono wrap-anywhere text-muted-foreground transition-colors hover:text-foreground"
                                    >
                                        {repository.repoIdentifier}
                                        <ExternalLink className="size-3.5 shrink-0" />
                                    </a>
                                ) : (
                                    <span className="font-mono text-muted-foreground">
                                        {repository.repoIdentifier}
                                    </span>
                                )}
                                {repository.packagePaths && (
                                    <div className="mt-1.5 flex flex-wrap items-center gap-1.5 text-muted-foreground">
                                        <FolderTree className="size-3.5" />
                                        {repository.packagePaths.map((path) => (
                                            <code
                                                key={path}
                                                className="rounded bg-muted px-1.5 py-0.5 font-mono text-xs"
                                            >
                                                {path}
                                            </code>
                                        ))}
                                    </div>
                                )}
                            </div>
                        </div>
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <Button
                                    variant="secondary"
                                    className="shrink-0"
                                    aria-label="Actions"
                                >
                                    <span className="hidden sm:inline">
                                        Actions
                                    </span>
                                    <EllipsisVertical className="size-4" />
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end">
                                <DropdownMenuItem onSelect={syncNow}>
                                    <RefreshCw />
                                    Sync Now
                                </DropdownMenuItem>
                                {repository.supportsWebhooks && (
                                    <DropdownMenuItem
                                        onSelect={() =>
                                            router.post(
                                                SyncWebhook.url([
                                                    organization.slug,
                                                    repository.uuid,
                                                ]),
                                            )
                                        }
                                    >
                                        <Webhook />
                                        {repository.supportsAutomaticWebhooks
                                            ? repository.webhookActive
                                                ? 'Re-register Webhook'
                                                : 'Register Webhook'
                                            : repository.webhookActive
                                              ? 'Reset Webhook Secret'
                                              : 'Activate Webhook'}
                                    </DropdownMenuItem>
                                )}
                                {canManageRepository && (
                                    <>
                                        <DropdownMenuSeparator />
                                        <DropdownMenuItem asChild>
                                            <Link
                                                href={edit.url({
                                                    organization:
                                                        organization.slug,
                                                    repository: repository.uuid,
                                                })}
                                            >
                                                <Settings />
                                                Edit
                                            </Link>
                                        </DropdownMenuItem>
                                    </>
                                )}
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </div>
                    <dl className="grid grid-cols-2 border-t md:grid-cols-4 md:divide-x">
                        <Vital label="Status">
                            <StatusDot
                                tone={statusTone(repository.syncStatus)}
                            />
                            {repository.syncStatusLabel ?? 'Pending'}
                        </Vital>
                        <Vital label="Last synced">
                            {repository.lastSyncedAt ? (
                                <RelativeTime
                                    datetime={repository.lastSyncedAt}
                                />
                            ) : (
                                'Never'
                            )}
                        </Vital>
                        <Vital label="Packages">
                            <span className="tabular-nums">
                                {packages.length}
                            </span>
                        </Vital>
                        <Vital label="Webhook">
                            <StatusDot
                                tone={
                                    repository.webhookActive
                                        ? 'success'
                                        : 'neutral'
                                }
                            />
                            {!repository.supportsWebhooks
                                ? 'Not supported'
                                : repository.webhookActive
                                  ? 'Active'
                                  : 'Not registered'}
                        </Vital>
                    </dl>
                </Card>

                {!repository.supportsAutomaticWebhooks &&
                    repository.supportsWebhooks && (
                        <WebhookSetupCard repository={repository} />
                    )}

                <div className="space-y-4">
                    <HeadingSmall
                        title="Packages"
                        description={
                            packages.length > 0
                                ? `${packages.length} package${packages.length === 1 ? '' : 's'} discovered from this repository`
                                : 'Packages discovered from this repository will appear here'
                        }
                    />
                    {packages.length > 0 ? (
                        <CardList>
                            {packages.map((pkg) => (
                                <Link
                                    key={pkg.uuid}
                                    href={show.url([
                                        organization.slug,
                                        pkg.uuid,
                                    ])}
                                    className="group flex items-center gap-3 px-4 py-3 transition-colors hover:bg-accent/50 sm:gap-6"
                                >
                                    <PackageCard package={pkg} hideRepository />
                                </Link>
                            ))}
                        </CardList>
                    ) : (
                        <Card>
                            <CardContent className="py-8 text-center">
                                <Package className="mx-auto mb-3 size-8 text-muted-foreground" />
                                <p className="font-medium">No packages found</p>
                                <p className="mt-1 text-sm text-muted-foreground">
                                    No packages have been discovered from this
                                    repository yet. Try syncing to discover
                                    packages.
                                </p>
                            </CardContent>
                        </Card>
                    )}
                </div>

                <div className="space-y-4">
                    <div className="flex flex-wrap items-end justify-between gap-4">
                        <HeadingSmall
                            title="Sync History"
                            description="Recent synchronization attempts and their results"
                        />
                        {syncLogs.length > 0 && (
                            <SyncHealthStrip
                                syncs={syncLogs}
                                className="items-start sm:items-end"
                            />
                        )}
                    </div>
                    {syncLogs.length === 0 ? (
                        <EmptyState
                            icon={History}
                            title="No syncs yet"
                            description="Run a first sync to discover packages and versions from this repository."
                            className="py-12"
                        >
                            <Button variant="secondary" onClick={syncNow}>
                                <RefreshCw />
                                Sync Now
                            </Button>
                        </EmptyState>
                    ) : (
                        <CardList>
                            {syncLogs.map((log) => (
                                <div
                                    key={log.uuid}
                                    className="flex items-center gap-3 px-4 py-3"
                                >
                                    <div>
                                        {log.status === 'success' && (
                                            <CheckCircle2 className="size-5 text-emerald-500" />
                                        )}
                                        {log.status === 'failed' && (
                                            <AlertCircle className="size-5 text-destructive" />
                                        )}
                                        {log.status === 'pending' && (
                                            <Loader2 className="size-5 animate-spin text-muted-foreground" />
                                        )}
                                    </div>
                                    <div className="min-w-0 flex-1">
                                        <span className="font-medium">
                                            {log.statusLabel}
                                        </span>
                                        <div className="flex flex-wrap items-center gap-x-2 text-sm text-muted-foreground">
                                            <RelativeTime
                                                datetime={log.startedAt}
                                                className="whitespace-nowrap"
                                            />
                                            <span className="hidden sm:inline">
                                                &middot;
                                            </span>
                                            <span className="whitespace-nowrap">
                                                {formatDuration(
                                                    log.startedAt,
                                                    log.completedAt,
                                                )}
                                            </span>
                                        </div>
                                    </div>
                                    <div className="flex shrink-0 items-center gap-3">
                                        {log.status !== 'failed' && (
                                            <div className="flex items-center gap-2.5 text-sm tabular-nums">
                                                <Tooltip>
                                                    <TooltipTrigger asChild>
                                                        <span
                                                            className={cn(
                                                                'inline-flex items-center gap-1.5',
                                                                log.versionsAdded >
                                                                    0
                                                                    ? 'text-emerald-600 dark:text-emerald-400'
                                                                    : 'text-muted-foreground/40',
                                                            )}
                                                        >
                                                            <PackagePlus className="size-4" />
                                                            +{log.versionsAdded}
                                                        </span>
                                                    </TooltipTrigger>
                                                    <TooltipContent>
                                                        {log.versionsAdded}{' '}
                                                        {log.versionsAdded === 1
                                                            ? 'version'
                                                            : 'versions'}{' '}
                                                        added
                                                    </TooltipContent>
                                                </Tooltip>
                                                <Tooltip>
                                                    <TooltipTrigger asChild>
                                                        <span
                                                            className={cn(
                                                                'inline-flex items-center gap-1.5',
                                                                log.versionsUpdated >
                                                                    0
                                                                    ? 'text-amber-600 dark:text-amber-400'
                                                                    : 'text-muted-foreground/40',
                                                            )}
                                                        >
                                                            <PackageCheck className="size-4" />
                                                            {
                                                                log.versionsUpdated
                                                            }
                                                        </span>
                                                    </TooltipTrigger>
                                                    <TooltipContent>
                                                        {log.versionsUpdated}{' '}
                                                        {log.versionsUpdated ===
                                                        1
                                                            ? 'version'
                                                            : 'versions'}{' '}
                                                        updated
                                                    </TooltipContent>
                                                </Tooltip>
                                                <Tooltip>
                                                    <TooltipTrigger asChild>
                                                        <span
                                                            className={cn(
                                                                'inline-flex items-center gap-1.5',
                                                                log.versionsRemoved >
                                                                    0
                                                                    ? 'text-red-600 dark:text-red-400'
                                                                    : 'text-muted-foreground/40',
                                                            )}
                                                        >
                                                            <PackageMinus className="size-4" />
                                                            -
                                                            {
                                                                log.versionsRemoved
                                                            }
                                                        </span>
                                                    </TooltipTrigger>
                                                    <TooltipContent>
                                                        {log.versionsRemoved}{' '}
                                                        {log.versionsRemoved ===
                                                        1
                                                            ? 'version'
                                                            : 'versions'}{' '}
                                                        removed
                                                    </TooltipContent>
                                                </Tooltip>
                                            </div>
                                        )}
                                        {(log.errorMessage ||
                                            distFailuresOf(log).length > 0) && (
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setSelectedLog(log)
                                                }
                                                className="text-sm text-destructive underline underline-offset-2 hover:text-destructive/80"
                                            >
                                                View error
                                            </button>
                                        )}
                                    </div>
                                </div>
                            ))}
                        </CardList>
                    )}
                </div>
                <Dialog
                    open={!!selectedLog}
                    onOpenChange={(open) => !open && setSelectedLog(null)}
                >
                    <DialogContent className="sm:max-w-2xl">
                        <DialogHeader>
                            <DialogTitle>Sync Error</DialogTitle>
                            <DialogDescription>
                                {selectedLog &&
                                    DateTime.fromISO(
                                        selectedLog.startedAt,
                                    ).toLocaleString(DateTime.DATETIME_SHORT)}
                            </DialogDescription>
                        </DialogHeader>
                        <pre className="max-h-80 overflow-auto rounded-md bg-muted p-4 text-sm whitespace-pre-wrap">
                            {selectedLog &&
                                [
                                    selectedLog.errorMessage,
                                    ...distFailuresOf(selectedLog).map(
                                        (failure) =>
                                            `Dist archive failed for ${failure.package} ${failure.version} (${failure.reference.slice(0, 7)}): ${failure.error}`,
                                    ),
                                ]
                                    .filter(Boolean)
                                    .join('\n\n')}
                        </pre>
                    </DialogContent>
                </Dialog>
            </div>
        </AppLayout>
    );
}

type DistFailure = {
    package: string;
    version: string;
    reference: string;
    error: string;
};

function distFailuresOf(log: SyncLogData): DistFailure[] {
    return (log.details?.dist_failures as DistFailure[] | undefined) ?? [];
}

function WebhookSetupCard({ repository }: { repository: RepositoryData }) {
    if (!repository.webhookActive) {
        return (
            <Card>
                <CardContent>
                    <div className="flex items-start gap-3">
                        <Webhook className="mt-0.5 size-5 text-muted-foreground" />
                        <div>
                            <p className="font-medium">
                                Auto-sync with webhooks
                            </p>
                            <p className="mt-1 text-sm text-muted-foreground">
                                Keep packages in sync automatically. Click
                                "Activate Webhook" in the Actions menu to get a
                                webhook URL you can add to your Git server
                                &mdash; Pricore will sync whenever you push.
                            </p>
                        </div>
                    </div>
                </CardContent>
            </Card>
        );
    }

    return (
        <Card>
            <CardContent className="space-y-4">
                <div className="flex items-start gap-3">
                    <Webhook className="mt-0.5 size-5 text-emerald-500" />
                    <div>
                        <p className="font-medium">Manual Webhook Setup</p>
                        <p className="mt-1 text-sm text-muted-foreground">
                            Configure your Git server to send a POST request to
                            this URL on push events. Include the secret as a
                            Bearer token, query parameter{' '}
                            <code className="rounded bg-muted px-1 py-0.5 text-xs">
                                ?token=...
                            </code>
                            , or{' '}
                            <code className="rounded bg-muted px-1 py-0.5 text-xs">
                                X-Webhook-Token
                            </code>{' '}
                            header.
                        </p>
                    </div>
                </div>
                <div className="space-y-3">
                    <div className="space-y-1.5">
                        <label className="text-sm font-medium">
                            Webhook URL
                        </label>
                        <div className="flex items-center gap-2">
                            <code className="flex-1 rounded-md bg-muted px-3 py-2 text-sm break-all">
                                {repository.webhookUrl}
                            </code>
                            {repository.webhookUrl && (
                                <CopyButton
                                    text={repository.webhookUrl}
                                    variant="outline"
                                />
                            )}
                        </div>
                    </div>
                    <div className="space-y-1.5">
                        <label className="text-sm font-medium">Secret</label>
                        {repository.webhookSecret ? (
                            <div className="flex items-center gap-2">
                                <code className="flex-1 rounded-md bg-muted px-3 py-2 text-sm break-all">
                                    {repository.webhookSecret}
                                </code>
                                <CopyButton
                                    text={repository.webhookSecret}
                                    variant="outline"
                                />
                            </div>
                        ) : (
                            <p className="text-sm text-muted-foreground">
                                Only organization owners and admins can view the
                                secret.
                            </p>
                        )}
                    </div>
                </div>
            </CardContent>
        </Card>
    );
}
