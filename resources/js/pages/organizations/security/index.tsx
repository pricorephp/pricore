import ScanSecurityController from '@/actions/App/Domains/Security/Http/Controllers/ScanSecurityController';
import SecurityDismissalController from '@/actions/App/Domains/Security/Http/Controllers/SecurityDismissalController';
import DismissAdvisoriesDialog from '@/components/dismiss-advisories-dialog';
import HeadingSmall from '@/components/heading-small';
import { StatCard } from '@/components/stats/stat-card';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardList } from '@/components/ui/card';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useOrganizationChannel } from '@/hooks/use-organization-channel';
import AppLayout from '@/layouts/app-layout';
import { createOrganizationBreadcrumb } from '@/lib/breadcrumbs';
import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    Copy,
    LoaderCircle,
    RefreshCw,
    Shield,
    ShieldAlert,
    TriangleAlert,
} from 'lucide-react';
import { DateTime } from 'luxon';
import { useCallback, useState } from 'react';

type OrganizationData =
    App.Domains.Organization.Contracts.Data.OrganizationData;
type PackageSecuritySummaryData =
    App.Domains.Security.Contracts.Data.PackageSecuritySummaryData;

type SecurityStatsData = App.Domains.Security.Contracts.Data.SecurityStatsData;
type MalwarePackageData =
    App.Domains.Security.Contracts.Data.MalwarePackageData;
type SecurityRemedyData =
    App.Domains.Security.Contracts.Data.SecurityRemedyData;
type SecurityDismissalData =
    App.Domains.Security.Contracts.Data.SecurityDismissalData;
type AdvisorySyncStatusData =
    App.Domains.Security.Contracts.Data.AdvisorySyncStatusData;

interface SecurityIndexProps {
    organization: OrganizationData;
    stats: SecurityStatsData;
    packages: PackageSecuritySummaryData[];
    filters: {
        severity: string;
        source: '' | 'own' | 'mirror';
        show: '' | 'all' | 'dismissed';
    };
    hasMirrors: boolean;
    advisorySyncStatus: AdvisorySyncStatusData;
    malwarePackages: MalwarePackageData[];
    dismissals: SecurityDismissalData[];
    dismissalReasons: Record<string, string>;
    canDismiss: boolean;
}

function SeverityDot({
    color,
    label,
    count,
}: {
    color: string;
    label: string;
    count: number;
}) {
    return (
        <div className="flex flex-col items-center justify-center gap-1 px-4">
            <div className="flex items-center gap-2">
                <span className={`size-2 shrink-0 rounded-full ${color}`} />
                <p className="text-2xl font-semibold tabular-nums">{count}</p>
            </div>
            <p className="text-sm text-muted-foreground">{label}</p>
        </div>
    );
}

function SeverityBadge({
    severity,
    count,
}: {
    severity: string;
    count: number;
}) {
    if (count === 0) return null;

    const variants: Record<
        string,
        {
            variant: 'destructive' | 'warning' | 'info' | 'secondary';
            className?: string;
            label: string;
        }
    > = {
        critical: { variant: 'destructive', label: 'Critical' },
        high: {
            variant: 'warning',
            className:
                'bg-orange-500/10 text-orange-700 dark:bg-orange-500/15 dark:text-orange-400',
            label: 'High',
        },
        medium: { variant: 'warning', label: 'Medium' },
        low: { variant: 'info', label: 'Low' },
        unknown: { variant: 'secondary', label: 'Unknown severity' },
    };

    const variant = variants[severity];
    if (!variant) return null;

    return (
        <Badge variant={variant.variant} className={variant.className}>
            {count} {variant.label}
        </Badge>
    );
}

function syncWarning(
    status: AdvisorySyncStatusData,
    auditsEnabled: boolean,
): { title: string; description: string } | null {
    if (!auditsEnabled) {
        return {
            title: 'Security scanning is turned off',
            description:
                'Packages are not checked for new vulnerabilities. An admin can turn scanning on in the organization settings.',
        };
    }

    if (!status.lastSyncedAt) {
        return {
            title: 'Packages have not been checked yet',
            description: status.lastSyncFailed
                ? 'Downloading the security advisories failed. Pricore tries again every 4 hours, and the logs show the cause.'
                : 'The security advisories have not been downloaded yet. This happens automatically within 4 hours.',
        };
    }

    if (status.isStale || status.lastSyncFailed) {
        return {
            title: status.isStale
                ? 'Security advisories are out of date'
                : 'The last advisory sync failed',
            description: status.lastSyncFailed
                ? 'Recent vulnerabilities may be missing. Pricore tries again every 4 hours, and the logs show the cause.'
                : 'Recent vulnerabilities may be missing. Check that the scheduler and queue workers are running.',
        };
    }

    if (status.isMalwareListStale) {
        return {
            title: 'The malware list is out of date',
            description:
                'Recently reported malware may not be blocked. Pricore updates the list every 15 minutes, and the logs show why that fails.',
        };
    }

    return null;
}

function MalwareSection({
    organization,
    packages,
}: {
    organization: OrganizationData;
    packages: MalwarePackageData[];
}) {
    return (
        <div className="space-y-4">
            <HeadingSmall
                title="Malware"
                description={
                    organization.malwareBlockingEnabled
                        ? 'Mirrored packages with versions reported as malware. Pricore blocks these versions.'
                        : 'Mirrored packages with versions reported as malware. Blocking is turned off, so they can still be installed.'
                }
            />
            <CardList>
                {packages.map((pkg, index) => (
                    <div
                        key={pkg.packageUuid}
                        className={`flex flex-wrap items-center gap-x-4 gap-y-2 px-5 py-4 ${index < packages.length - 1 ? 'border-b' : ''}`}
                    >
                        <div className="min-w-0 flex-1">
                            <Link
                                href={`/organizations/${organization.slug}/packages/${pkg.packageUuid}`}
                                className="font-medium hover:underline"
                            >
                                {pkg.packageName}
                            </Link>
                            <p className="truncate text-sm text-muted-foreground">
                                {pkg.versions.slice(0, 5).join(', ')}
                                {pkg.versions.length > 5 &&
                                    ` and ${pkg.versions.length - 5} more`}
                            </p>
                        </div>
                        {pkg.downloadCount > 0 ? (
                            <Badge variant="destructive">
                                Installed {pkg.downloadCount}{' '}
                                {pkg.downloadCount === 1 ? 'time' : 'times'}
                                {pkg.lastDownloadedAt &&
                                    `, last ${DateTime.fromISO(pkg.lastDownloadedAt).toRelative()}`}
                            </Badge>
                        ) : (
                            <Badge variant="secondary">Never installed</Badge>
                        )}
                        <a
                            href={pkg.url}
                            target="_blank"
                            rel="noreferrer"
                            className="text-sm underline underline-offset-4 hover:no-underline"
                        >
                            Report
                        </a>
                    </div>
                ))}
            </CardList>
        </div>
    );
}

const MAX_REMEDIES = 5;

function Remedies({
    pkg,
    onDismiss,
}: {
    pkg: PackageSecuritySummaryData;
    onDismiss: ((remedy: SecurityRemedyData) => void) | null;
}) {
    const [expanded, setExpanded] = useState(false);

    if (pkg.remedies.length === 0) return null;

    const hidden = expanded ? 0 : pkg.remedies.length - MAX_REMEDIES;

    return (
        <ul className="mt-2 space-y-1 text-sm">
            {pkg.remedies
                .slice(0, expanded ? undefined : MAX_REMEDIES)
                .map((remedy) => (
                    <li
                        key={`${remedy.dependencyName}|${remedy.fixedIn}`}
                        className="flex items-start justify-between gap-4"
                    >
                        <span>
                            {remedy.summary}{' '}
                            <span className="text-muted-foreground">
                                {remedy.advisories.length}{' '}
                                {remedy.advisories.length === 1
                                    ? 'advisory'
                                    : 'advisories'}{' '}
                                in {remedy.versions.slice(0, 3).join(', ')}
                                {remedy.versions.length > 3 &&
                                    ` and ${remedy.versions.length - 3} more`}
                            </span>
                        </span>
                        {onDismiss && (
                            <button
                                type="button"
                                onClick={() => onDismiss(remedy)}
                                className="shrink-0 text-muted-foreground underline-offset-4 hover:text-foreground hover:underline"
                            >
                                Dismiss
                            </button>
                        )}
                    </li>
                ))}
            {hidden > 0 && (
                <li>
                    <button
                        type="button"
                        onClick={() => setExpanded(true)}
                        className="text-muted-foreground underline-offset-4 hover:text-foreground hover:underline"
                    >
                        Show {hidden} more
                    </button>
                </li>
            )}
        </ul>
    );
}

function DismissalList({
    organization,
    dismissals,
    canDismiss,
}: {
    organization: OrganizationData;
    dismissals: SecurityDismissalData[];
    canDismiss: boolean;
}) {
    if (dismissals.length === 0) {
        return (
            <Card>
                <CardContent className="py-12 text-center">
                    <Shield className="mx-auto mb-3 h-10 w-10 text-muted-foreground/50" />
                    <p className="text-lg font-medium">Nothing dismissed</p>
                </CardContent>
            </Card>
        );
    }

    return (
        <CardList>
            {dismissals.map((dismissal, index) => (
                <div
                    key={dismissal.uuids[0]}
                    className={`flex items-start justify-between gap-4 px-5 py-4 ${index < dismissals.length - 1 ? 'border-b' : ''}`}
                >
                    <div className="min-w-0 space-y-1 text-sm">
                        <Link
                            href={`/organizations/${organization.slug}/packages/${dismissal.packageUuid}`}
                            className="text-base font-medium hover:underline"
                        >
                            {dismissal.packageName}
                        </Link>
                        <p>
                            {dismissal.advisoryTitles.length === 1
                                ? dismissal.advisoryTitles[0]
                                : `${dismissal.advisoryTitles.length} advisories`}
                            {dismissal.dependencyName &&
                                ` for ${dismissal.dependencyName}`}
                        </p>
                        <p className="text-muted-foreground">
                            {dismissal.reasonLabel}
                            {dismissal.note && `: ${dismissal.note}`}
                        </p>
                        <p className="text-muted-foreground">
                            Dismissed by{' '}
                            {dismissal.dismissedBy ?? 'a removed user'}{' '}
                            {DateTime.fromISO(
                                dismissal.dismissedAt,
                            ).toRelative()}
                            {dismissal.expiresAt
                                ? `, until ${DateTime.fromISO(dismissal.expiresAt).toLocaleString(DateTime.DATE_MED)}`
                                : ', until restored'}
                        </p>
                    </div>
                    {canDismiss && (
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={() =>
                                router.delete(
                                    SecurityDismissalController.destroy.url(
                                        organization.slug,
                                    ),
                                    {
                                        data: { dismissals: dismissal.uuids },
                                        preserveScroll: true,
                                    },
                                )
                            }
                        >
                            Restore
                        </Button>
                    )}
                </div>
            ))}
        </CardList>
    );
}

export default function SecurityIndex({
    organization,
    stats,
    packages,
    filters,
    hasMirrors,
    advisorySyncStatus,
    malwarePackages,
    dismissals,
    dismissalReasons,
    canDismiss,
}: SecurityIndexProps) {
    const { auth } = usePage<{
        auth: { organizations: OrganizationData[] };
    }>().props;

    const breadcrumbs = [
        createOrganizationBreadcrumb(organization, auth.organizations),
        {
            title: 'Security',
            href: `/organizations/${organization.slug}/security`,
        },
    ];

    const isUnchecked =
        !advisorySyncStatus.lastSyncedAt || !organization.securityAuditsEnabled;
    const warning = syncWarning(
        advisorySyncStatus,
        organization.securityAuditsEnabled,
    );

    const [dismissing, setDismissing] = useState<{
        packageUuid: string;
        remedy: SecurityRemedyData;
    } | null>(null);
    const [scanning, setScanning] = useState(false);
    const onScanComplete = useCallback(() => setScanning(false), []);
    const subscribed = useOrganizationChannel(organization.uuid, {
        page: 'security',
        onScanComplete,
    });

    const handleScan = () => {
        setScanning(true);
        // Reverb is optional, and the scan may finish before Echo connects.
        const waitForEvent =
            subscribed.current && organization.securityAuditsEnabled;
        router.post(
            ScanSecurityController.url(organization.slug),
            {},
            {
                onError: onScanComplete,
                onCancel: onScanComplete,
                onFinish: () => {
                    if (!waitForEvent) onScanComplete();
                },
            },
        );
    };

    const applyFilters = (next: Partial<SecurityIndexProps['filters']>) => {
        const { severity, source, show } = { ...filters, ...next };
        const params: Record<string, string> = {};
        if (severity) {
            params.severity = severity;
        }
        if (source) {
            params.source = source;
        }
        if (show) {
            params.show = show;
        }
        router.get(`/organizations/${organization.slug}/security`, params, {
            only: ['packages', 'filters'],
            preserveScroll: true,
            preserveState: true,
            replace: true,
        });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`Security - ${organization.name}`} />

            <div className="mx-auto w-full max-w-7xl space-y-6 p-4 sm:p-6">
                <div className="flex items-center justify-between gap-4">
                    <div className="space-y-1">
                        <h1 className="text-xl font-medium">Security</h1>
                        <p className="text-muted-foreground">
                            {advisorySyncStatus.lastSyncedAt
                                ? `Advisories last synced ${DateTime.fromISO(advisorySyncStatus.lastSyncedAt).toRelative()}`
                                : 'Advisories have not been synced yet'}
                        </p>
                    </div>
                    <Button
                        variant="outline"
                        size="sm"
                        onClick={handleScan}
                        disabled={scanning}
                    >
                        {scanning ? (
                            <LoaderCircle className="h-4 w-4 animate-spin" />
                        ) : (
                            <RefreshCw className="h-4 w-4" />
                        )}
                        Scan Now
                    </Button>
                </div>

                {warning && (
                    <Alert>
                        <TriangleAlert className="text-amber-500" />
                        <AlertTitle>{warning.title}</AlertTitle>
                        <AlertDescription>
                            {warning.description}
                        </AlertDescription>
                    </Alert>
                )}

                <div className="grid gap-4 sm:grid-cols-2">
                    <StatCard
                        title="Needs action"
                        value={stats.totalVulnerabilities}
                        icon={ShieldAlert}
                        variant={
                            stats.totalVulnerabilities > 0
                                ? 'danger'
                                : 'default'
                        }
                    />
                    <Card>
                        <CardContent
                            className={`grid h-full divide-x px-2 py-5 sm:px-(--panel-padding) ${stats.unknownCount > 0 ? 'grid-cols-5' : 'grid-cols-4'}`}
                        >
                            <SeverityDot
                                color="bg-red-500"
                                label="Critical"
                                count={stats.criticalCount}
                            />
                            <SeverityDot
                                color="bg-orange-500"
                                label="High"
                                count={stats.highCount}
                            />
                            <SeverityDot
                                color="bg-amber-500"
                                label="Medium"
                                count={stats.mediumCount}
                            />
                            <SeverityDot
                                color="bg-blue-500"
                                label="Low"
                                count={stats.lowCount}
                            />
                            {stats.unknownCount > 0 && (
                                <SeverityDot
                                    color="bg-muted-foreground"
                                    label="Unknown"
                                    count={stats.unknownCount}
                                />
                            )}
                        </CardContent>
                    </Card>
                </div>

                {malwarePackages.length > 0 && (
                    <MalwareSection
                        organization={organization}
                        packages={malwarePackages}
                    />
                )}

                <div className="space-y-4">
                    <div className="flex flex-wrap items-center justify-between gap-4">
                        <HeadingSmall
                            title="Affected Packages"
                            description={
                                filters.show === 'dismissed'
                                    ? 'Advisories an admin decided need no action. Those that expire return to the list'
                                    : filters.show
                                      ? 'Every advisory for the latest or dev version, including those that updating dependencies avoids'
                                      : 'The latest or dev version is vulnerable, or allows no fixed version of a dependency'
                            }
                        />
                        <div className="flex flex-wrap items-center gap-2">
                            <Select
                                value={filters.show || 'affected'}
                                onValueChange={(value) =>
                                    applyFilters({
                                        show:
                                            value === 'affected'
                                                ? ''
                                                : (value as
                                                      'all' | 'dismissed'),
                                    })
                                }
                            >
                                <SelectTrigger className="w-40">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="affected">
                                        Needs action
                                    </SelectItem>
                                    <SelectItem value="all">
                                        All advisories
                                    </SelectItem>
                                    <SelectItem value="dismissed">
                                        Dismissed
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                            {(hasMirrors || filters.source) && (
                                <Select
                                    value={filters.source || 'all'}
                                    onValueChange={(value) =>
                                        applyFilters({
                                            source:
                                                value === 'all'
                                                    ? ''
                                                    : (value as
                                                          'own' | 'mirror'),
                                        })
                                    }
                                >
                                    <SelectTrigger className="w-44">
                                        <SelectValue placeholder="All packages" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="all">
                                            All packages
                                        </SelectItem>
                                        <SelectItem value="own">
                                            Own packages
                                        </SelectItem>
                                        <SelectItem value="mirror">
                                            Mirrored packages
                                        </SelectItem>
                                    </SelectContent>
                                </Select>
                            )}
                            <Select
                                value={filters.severity || 'all'}
                                onValueChange={(value) =>
                                    applyFilters({
                                        severity: value === 'all' ? '' : value,
                                    })
                                }
                            >
                                <SelectTrigger className="w-40">
                                    <SelectValue placeholder="All severities" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">
                                        All severities
                                    </SelectItem>
                                    <SelectItem value="critical">
                                        Critical
                                    </SelectItem>
                                    <SelectItem value="high">High</SelectItem>
                                    <SelectItem value="medium">
                                        Medium
                                    </SelectItem>
                                    <SelectItem value="low">Low</SelectItem>
                                    <SelectItem value="unknown">
                                        Unknown
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        </div>
                    </div>

                    {filters.show === 'dismissed' ? (
                        <DismissalList
                            organization={organization}
                            dismissals={dismissals}
                            canDismiss={canDismiss}
                        />
                    ) : packages.length === 0 ? (
                        <Card>
                            <CardContent className="py-12 text-center">
                                <Shield className="mx-auto mb-3 h-10 w-10 text-muted-foreground/50" />
                                <p className="text-lg font-medium">
                                    {isUnchecked
                                        ? 'Not checked'
                                        : stats.otherCount > 0
                                          ? 'Nothing needs action'
                                          : 'No vulnerabilities found'}
                                </p>
                                <p className="mt-1 text-muted-foreground">
                                    {filters.severity || filters.source
                                        ? 'No packages match the selected filters.'
                                        : isUnchecked
                                          ? 'Results appear here once packages have been checked against security advisories.'
                                          : stats.otherCount > 0
                                            ? `${stats.otherCount} ${stats.otherCount === 1 ? 'advisory is' : 'advisories are'} avoided by updating dependencies, or only ${stats.otherCount === 1 ? 'concerns' : 'concern'} development.`
                                            : 'All packages are clear of known security advisories.'}
                                </p>
                                {stats.otherCount > 0 && !filters.show && (
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        className="mt-4"
                                        onClick={() =>
                                            applyFilters({ show: 'all' })
                                        }
                                    >
                                        Show all advisories
                                    </Button>
                                )}
                            </CardContent>
                        </Card>
                    ) : (
                        <CardList>
                            {packages.map((pkg, index) => (
                                <div
                                    key={pkg.packageUuid}
                                    className={`px-5 py-4 ${index < packages.length - 1 ? 'border-b' : ''}`}
                                >
                                    <div className="min-w-0 flex-1">
                                        <div className="flex items-center gap-2">
                                            <Link
                                                href={`/organizations/${organization.slug}/packages/${pkg.packageUuid}`}
                                                className="truncate font-medium hover:underline"
                                            >
                                                {pkg.packageName}
                                            </Link>
                                            {pkg.mirrorName && (
                                                <Badge variant="outline">
                                                    <Copy />
                                                    {pkg.mirrorName}
                                                </Badge>
                                            )}
                                        </div>
                                        <div className="mt-1.5 flex flex-wrap items-center gap-2">
                                            <SeverityBadge
                                                severity="critical"
                                                count={pkg.criticalCount}
                                            />
                                            <SeverityBadge
                                                severity="high"
                                                count={pkg.highCount}
                                            />
                                            <SeverityBadge
                                                severity="medium"
                                                count={pkg.mediumCount}
                                            />
                                            <SeverityBadge
                                                severity="low"
                                                count={pkg.lowCount}
                                            />
                                            <SeverityBadge
                                                severity="unknown"
                                                count={pkg.unknownCount}
                                            />
                                            {pkg.otherCount > 0 && (
                                                <span className="text-sm text-muted-foreground">
                                                    {pkg.otherCount} avoidable
                                                    or development only
                                                </span>
                                            )}
                                        </div>
                                        <Remedies
                                            pkg={pkg}
                                            onDismiss={
                                                canDismiss
                                                    ? (remedy) =>
                                                          setDismissing({
                                                              packageUuid:
                                                                  pkg.packageUuid,
                                                              remedy,
                                                          })
                                                    : null
                                            }
                                        />
                                    </div>
                                </div>
                            ))}
                        </CardList>
                    )}
                </div>
            </div>

            {dismissing && (
                <DismissAdvisoriesDialog
                    organizationSlug={organization.slug}
                    packageUuid={dismissing.packageUuid}
                    remedy={dismissing.remedy}
                    reasons={dismissalReasons}
                    onClose={() => setDismissing(null)}
                />
            )}
        </AppLayout>
    );
}
