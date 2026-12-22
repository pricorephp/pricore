import {
    edit,
    index,
    show,
} from '@/actions/App/Domains/Project/Http/Controllers/ProjectController';
import SyncProjectController from '@/actions/App/Domains/Project/Http/Controllers/SyncProjectController';
import { CommandLine } from '@/components/command-line';
import { EmptyState } from '@/components/empty-state';
import GitProviderIcon, {
    getProviderColor,
} from '@/components/git-provider-icon';
import { SeverityBadge } from '@/components/severity-badge';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardList } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Skeleton } from '@/components/ui/skeleton';
import { Spinner } from '@/components/ui/spinner';
import { useOrganizationChannel } from '@/hooks/use-organization-channel';
import AppLayout from '@/layouts/app-layout';
import { advisorySyncWarning } from '@/lib/advisory-sync-warning';
import { createOrganizationBreadcrumb } from '@/lib/breadcrumbs';
import { cn } from '@/lib/utils';
import { Head, Link, router, usePage, usePoll } from '@inertiajs/react';
import {
    ExternalLink,
    GitBranch,
    RefreshCw,
    Search,
    Settings,
    ShieldCheck,
    TriangleAlert,
} from 'lucide-react';
import { DateTime } from 'luxon';
import { type ReactNode, useEffect, useState } from 'react';

type OrganizationData =
    App.Domains.Organization.Contracts.Data.OrganizationData;
type ProjectData = App.Domains.Project.Contracts.Data.ProjectData;
type ProjectProblemData = App.Domains.Project.Contracts.Data.ProjectProblemData;
type ProjectProblemsData =
    App.Domains.Project.Contracts.Data.ProjectProblemsData;
type ProjectPackageData = App.Domains.Project.Contracts.Data.ProjectPackageData;
type PackageBlockerData = App.Domains.Project.Contracts.Data.PackageBlockerData;

interface ProjectShowProps {
    organization: OrganizationData;
    project: ProjectData;
    /** Null when security scanning is turned off */
    problems: ProjectProblemsData | null;
    packages?: ProjectPackageData[];
    advisorySyncStatus: App.Domains.Security.Contracts.Data.AdvisorySyncStatusData;
    canManageProject: boolean;
}

const HIDDEN_PACKAGE = "a package you can't access";
const BLOCKERS_SHOWN = 3;

function DependencyPath({ path }: { path: Array<string | null> }) {
    if (path.length === 0) return null;

    return (
        <>
            Installed through{' '}
            {path.map((name, position) => (
                <span key={position}>
                    {position > 0 && ' → '}
                    {name ?? HIDDEN_PACKAGE}
                </span>
            ))}
        </>
    );
}

function Blockers({
    organization,
    blockers,
}: {
    organization: OrganizationData;
    blockers: PackageBlockerData[];
}) {
    const [expanded, setExpanded] = useState(false);
    const shown = expanded ? blockers : blockers.slice(0, BLOCKERS_SHOWN);
    const hidden = blockers.length - shown.length;

    return (
        <ul className="space-y-0.5">
            {shown.map((blocker, position) => (
                <li key={position}>
                    {blocker.ownPackageUuid ? (
                        <Link
                            href={`/organizations/${organization.slug}/packages/${blocker.ownPackageUuid}`}
                            className="font-medium underline underline-offset-4 hover:no-underline"
                        >
                            {blocker.name}
                        </Link>
                    ) : (
                        <span className="font-medium">
                            {blocker.name ?? HIDDEN_PACKAGE}
                        </span>
                    )}{' '}
                    requires {blocker.as && `${blocker.as} `}
                    <code className="font-mono">{blocker.constraint}</code>
                    {blocker.ownPackageUuid && (
                        <span className="text-muted-foreground">
                            . This is your own package, so release a version
                            that allows more.
                        </span>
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

function Resolution({
    organization,
    problem,
}: {
    organization: OrganizationData;
    problem: ProjectProblemData;
}) {
    const majorNote = problem.isMajorUpdate && (
        <> This is a new major version, so check its upgrade guide.</>
    );
    const command = problem.command && (
        <CommandLine command={problem.command} />
    );

    if (problem.malwareUrl) {
        return (
            <p>
                Version {problem.version} was reported as malware. Remove it,
                and replace the credentials of every machine that installed it.{' '}
                <a
                    href={problem.malwareUrl}
                    target="_blank"
                    rel="noreferrer"
                    className="underline underline-offset-4 hover:no-underline"
                >
                    Read the report
                </a>
            </p>
        );
    }

    switch (problem.resolution) {
        case 'update':
            return command;

        case 'raise_constraint':
            return (
                <>
                    <p>
                        Your composer.json requires{' '}
                        <code className="font-mono">
                            {problem.projectConstraint}
                        </code>
                        , which has no fixed version. The first one is{' '}
                        {problem.fixedIn}.{majorNote}
                    </p>
                    {command}
                </>
            );

        case 'blocked':
            return (
                <>
                    <p>
                        Fixed in {problem.fixedIn}, but these requirements don't
                        allow it yet.{majorNote}
                    </p>
                    {problem.projectConstraint && (
                        <p>
                            <span className="font-medium">
                                Your composer.json
                            </span>{' '}
                            requires{' '}
                            <code className="font-mono">
                                {problem.projectConstraint}
                            </code>
                        </p>
                    )}
                    <Blockers
                        organization={organization}
                        blockers={problem.blockers}
                    />
                    {command}
                </>
            );

        case 'no_fix':
            return (
                <p>
                    No fixed version is known yet.
                    {problem.abandoned
                        ? ` The package is abandoned; its maintainers suggest ${problem.abandoned} instead.`
                        : problem.abandoned === '' &&
                          ' The package is abandoned, so look for a replacement.'}
                </p>
            );

        default:
            return <p>Pricore can't tell which version fixes this.</p>;
    }
}

function ProblemRow({
    organization,
    problem,
}: {
    organization: OrganizationData;
    problem: ProjectProblemData;
}) {
    const [isOpen, setIsOpen] = useState(false);
    const advisoryCount = problem.advisories.length;

    return (
        <div className="grid gap-x-8 gap-y-3 px-5 py-4 lg:grid-cols-2">
            <div className="min-w-0 space-y-1">
                <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                    <span className="font-medium wrap-anywhere">
                        {problem.name}
                    </span>
                    <span className="font-mono text-sm text-muted-foreground">
                        {problem.version}
                        {problem.resolution === 'update' &&
                            problem.fixedIn &&
                            ` → ${problem.fixedIn} or later`}
                    </span>
                    {problem.malwareUrl && (
                        <Badge variant="destructive">Malware</Badge>
                    )}
                    {problem.severity && (
                        <SeverityBadge severity={problem.severity} />
                    )}
                    {problem.isDev && <Badge variant="outline">Dev</Badge>}
                </div>
                <p className="text-sm text-muted-foreground">
                    <DependencyPath path={problem.dependencyPath} />
                </p>
                {advisoryCount > 0 && (
                    <div className="text-sm">
                        <button
                            type="button"
                            aria-expanded={isOpen}
                            onClick={() => setIsOpen(!isOpen)}
                            className="text-muted-foreground underline-offset-4 hover:text-foreground hover:underline"
                        >
                            {isOpen ? 'Hide' : 'Show'} {advisoryCount}{' '}
                            {advisoryCount === 1 ? 'advisory' : 'advisories'}
                        </button>
                        {isOpen && (
                            <ul className="mt-2 space-y-2">
                                {problem.advisories.map((advisory) => (
                                    <li
                                        key={advisory.uuid}
                                        className="flex items-start gap-2"
                                    >
                                        <SeverityBadge
                                            severity={advisory.severity}
                                        />
                                        <span className="min-w-0">
                                            {advisory.link ? (
                                                <a
                                                    href={advisory.link}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className="hover:underline"
                                                >
                                                    {advisory.title}
                                                </a>
                                            ) : (
                                                advisory.title
                                            )}{' '}
                                            <span className="text-muted-foreground">
                                                {advisory.cve}
                                            </span>
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                )}
            </div>
            <div className="min-w-0 space-y-2 text-sm">
                <Resolution organization={organization} problem={problem} />
            </div>
        </div>
    );
}

function ProblemsTab({
    organization,
    project,
    problems,
    advisoriesSynced,
}: {
    organization: OrganizationData;
    project: ProjectData;
    problems: ProjectProblemsData;
    advisoriesSynced: boolean;
}) {
    const updatable = problems.problems.filter(
        (problem) => problem.resolution === 'update' && !problem.malwareUrl,
    ).length;

    if (problems.problems.length === 0 && problems.uncheckable.length === 0) {
        // The warning above says why nothing was found.
        if (!advisoriesSynced) return null;

        return (
            <EmptyState
                icon={ShieldCheck}
                title="No known vulnerabilities"
                description="Pricore keeps comparing the installed versions with new advisories, also when nobody pushes to this project."
            />
        );
    }

    return (
        <div className="space-y-6">
            {problems.updateAllCommand && (
                <Card>
                    <CardContent className="space-y-3">
                        <div>
                            <h2 className="text-lg font-medium">
                                Update {updatable} of {problems.problems.length}{' '}
                                vulnerable packages with one command
                            </h2>
                            <p className="text-muted-foreground">
                                Run this in{' '}
                                {project.path ? (
                                    <code>{project.path}</code>
                                ) : (
                                    'your project'
                                )}
                                , run your tests and commit composer.lock.
                                Pricore checks it again when you push.
                            </p>
                        </div>
                        <CommandLine command={problems.updateAllCommand} />
                        <p className="text-sm text-muted-foreground">
                            This follows from what your installed packages
                            require. Composer has the last word: an update can
                            still be held back, for instance by your PHP
                            version.
                        </p>
                    </CardContent>
                </Card>
            )}

            {problems.problems.length > 0 && (
                <CardList>
                    {problems.problems.map((problem) => (
                        <ProblemRow
                            key={problem.uuid}
                            organization={organization}
                            problem={problem}
                        />
                    ))}
                </CardList>
            )}

            {problems.uncheckable.length > 0 && (
                <p className="text-sm text-muted-foreground">
                    Not checked, because advisories can't be compared with a
                    branch:{' '}
                    {problems.uncheckable
                        .map((pkg) => `${pkg.name} ${pkg.version}`)
                        .join(', ')}
                    .
                </p>
            )}
        </div>
    );
}

function PackagesTab({
    organization,
    packages,
}: {
    organization: OrganizationData;
    packages?: ProjectPackageData[];
}) {
    const [query, setQuery] = useState('');

    if (!packages) {
        return (
            <div className="space-y-2">
                {Array.from({ length: 6 }, (_, position) => (
                    <Skeleton key={position} className="h-14 w-full" />
                ))}
            </div>
        );
    }

    const shown = packages.filter((pkg) =>
        pkg.name.includes(query.trim().toLowerCase()),
    );

    return (
        <div className="space-y-4">
            <div className="relative">
                <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
                <Input
                    type="search"
                    aria-label="Search packages"
                    placeholder="Search packages..."
                    value={query}
                    onChange={(e) => setQuery(e.target.value)}
                    className="pl-9"
                />
            </div>

            {shown.length > 0 ? (
                <CardList>
                    {shown.map((pkg) => (
                        <div
                            key={pkg.name}
                            className="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3"
                        >
                            <div className="min-w-0 flex-1 basis-60">
                                <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                                    {pkg.packageUuid ? (
                                        <Link
                                            href={`/organizations/${organization.slug}/packages/${pkg.packageUuid}`}
                                            className="font-medium wrap-anywhere hover:underline"
                                        >
                                            {pkg.name}
                                        </Link>
                                    ) : (
                                        <span className="font-medium wrap-anywhere">
                                            {pkg.name}
                                        </span>
                                    )}
                                    {pkg.isOwn && <Badge>Your package</Badge>}
                                    {pkg.isDev && (
                                        <Badge variant="outline">Dev</Badge>
                                    )}
                                    {pkg.hasProblem && (
                                        <Badge variant="destructive">
                                            Vulnerable
                                        </Badge>
                                    )}
                                </div>
                                <p className="text-sm text-muted-foreground">
                                    {pkg.constraint ? (
                                        <>
                                            composer.json requires{' '}
                                            <code className="font-mono">
                                                {pkg.constraint}
                                            </code>
                                        </>
                                    ) : (
                                        <DependencyPath
                                            path={pkg.dependencyPath}
                                        />
                                    )}
                                </p>
                            </div>
                            <div className="flex items-center gap-2 font-mono text-sm">
                                {pkg.isBehind && (
                                    <Badge
                                        variant="warning"
                                        className="font-sans"
                                    >
                                        {pkg.latestVersion} available
                                    </Badge>
                                )}
                                {pkg.version}
                            </div>
                        </div>
                    ))}
                </CardList>
            ) : (
                <EmptyState
                    icon={Search}
                    title="No packages found"
                    description={
                        packages.length === 0
                            ? 'The lock file has no packages.'
                            : 'No installed package has this in its name.'
                    }
                />
            )}
        </div>
    );
}

function ReadState({
    organization,
    project,
    canManageProject,
}: {
    organization: OrganizationData;
    project: ProjectData;
    canManageProject: boolean;
}) {
    const settingsLink = canManageProject && (
        <Link
            href={edit.url([organization.slug, project.uuid])}
            className="font-medium text-foreground underline underline-offset-4 hover:no-underline"
        >
            Open the project settings
        </Link>
    );

    if (project.syncStatus === 'missing_lock_file') {
        return (
            <Notice title="No composer.lock found">
                <p>
                    Pricore looked for{' '}
                    <code>
                        {project.path ? `${project.path}/` : ''}composer.lock
                    </code>{' '}
                    on {project.syncedBranch}. Commit it, or choose another
                    branch. Pricore looks again on every push. {settingsLink}
                </p>
            </Notice>
        );
    }

    if (project.syncStatus === 'failed') {
        return (
            <Notice title="The lock file can't be read">
                <p className="wrap-anywhere">
                    {project.syncError} {settingsLink}
                </p>
                {project.lastSyncedAt && (
                    <p>
                        What you see here is from{' '}
                        {DateTime.fromISO(project.lastSyncedAt).toRelative()}.
                    </p>
                )}
            </Notice>
        );
    }

    return null;
}

function Notice({ title, children }: { title: string; children: ReactNode }) {
    return (
        <Alert>
            <TriangleAlert className="text-amber-500" />
            <AlertTitle>{title}</AlertTitle>
            <AlertDescription>{children}</AlertDescription>
        </Alert>
    );
}

export default function ProjectShow({
    organization,
    project,
    problems,
    packages,
    advisorySyncStatus,
    canManageProject,
}: ProjectShowProps) {
    const { auth } = usePage<{
        auth: { organizations: OrganizationData[] };
    }>().props;
    const [activeTab, setActiveTab] = useState<'problems' | 'packages'>(
        problems ? 'problems' : 'packages',
    );

    useOrganizationChannel(organization.uuid, {
        page: 'project',
        uuid: project.uuid,
    });

    const isReading = project.syncStatus === 'pending';
    const { start, stop } = usePoll(
        3000,
        { only: ['project', 'problems', 'packages'] },
        { autoStart: false },
    );
    useEffect(() => {
        if (isReading) start();
        else stop();
        // start and stop are new functions on every render.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [isReading]);

    const hasLockFile =
        project.lockChangedAt !== null ||
        !!problems?.problems.length ||
        project.problemCounts !== null ||
        (packages?.length ?? 0) > 0;
    const warning = advisorySyncWarning(
        advisorySyncStatus,
        organization.securityAuditsEnabled,
    );

    const breadcrumbs = [
        createOrganizationBreadcrumb(organization, auth.organizations),
        { title: 'Projects', href: index.url(organization.slug) },
        {
            title: project.name,
            href: show.url([organization.slug, project.uuid]),
        },
    ];

    const tabs = [
        ...(problems
            ? [
                  {
                      value: 'problems' as const,
                      label: 'Vulnerabilities',
                      count: problems.problems.length,
                  },
              ]
            : []),
        {
            value: 'packages' as const,
            label: 'Packages',
            count: packages?.length,
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${project.name} - ${organization.name}`} />

            <div className="mx-auto w-full max-w-7xl space-y-6 p-4 sm:p-6">
                <header className="flex flex-col gap-4 md:flex-row md:items-start md:justify-between">
                    <div className="flex min-w-0 gap-4">
                        <GitProviderIcon
                            provider={project.provider}
                            className={`hidden size-12 shrink-0 sm:block ${getProviderColor(project.provider)}`}
                        />
                        <div className="min-w-0 space-y-1.5">
                            <h1 className="text-2xl font-semibold tracking-tight wrap-anywhere">
                                {project.name}
                            </h1>
                            <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-muted-foreground">
                                {project.repositoryUrl ? (
                                    <a
                                        href={project.repositoryUrl}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="inline-flex items-center gap-1.5 wrap-anywhere hover:text-foreground hover:underline"
                                    >
                                        {project.repositoryIdentifier}
                                        <ExternalLink className="size-3.5" />
                                    </a>
                                ) : (
                                    <span className="wrap-anywhere">
                                        {project.repositoryIdentifier}
                                    </span>
                                )}
                                {project.syncedBranch && (
                                    <span className="inline-flex items-center gap-1.5">
                                        <GitBranch className="size-3.5" />
                                        {project.syncedBranch}
                                    </span>
                                )}
                                {project.lockChangedAt && (
                                    <span
                                        title={DateTime.fromISO(
                                            project.lockChangedAt,
                                        ).toLocaleString(
                                            DateTime.DATETIME_FULL,
                                        )}
                                    >
                                        composer.lock changed{' '}
                                        {DateTime.fromISO(
                                            project.lockChangedAt,
                                        ).toRelative()}
                                    </span>
                                )}
                            </div>
                        </div>
                    </div>
                    {canManageProject && (
                        <div className="flex shrink-0 gap-2">
                            <Button
                                variant="outline"
                                disabled={isReading}
                                onClick={() =>
                                    router.post(
                                        SyncProjectController.url([
                                            organization.slug,
                                            project.uuid,
                                        ]),
                                        {},
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                {isReading ? (
                                    <Spinner className="size-4" />
                                ) : (
                                    <RefreshCw className="size-4" />
                                )}
                                {isReading ? 'Reading...' : 'Read Again'}
                            </Button>
                            <Button variant="outline" asChild>
                                <Link
                                    href={edit.url([
                                        organization.slug,
                                        project.uuid,
                                    ])}
                                >
                                    <Settings className="size-4" />
                                    Settings
                                </Link>
                            </Button>
                        </div>
                    )}
                </header>

                <ReadState
                    organization={organization}
                    project={project}
                    canManageProject={canManageProject}
                />

                {warning && (
                    <Notice title={warning.title}>{warning.description}</Notice>
                )}

                {isReading && !hasLockFile && (
                    <EmptyState
                        title="Reading the lock file"
                        description="This usually takes less than a minute. The page updates by itself."
                    >
                        <Spinner className="size-6" />
                    </EmptyState>
                )}

                {hasLockFile && (
                    <div className="space-y-6">
                        <nav className="flex gap-6 border-b">
                            {tabs.map((tab) => (
                                <button
                                    key={tab.value}
                                    type="button"
                                    onClick={() => setActiveTab(tab.value)}
                                    className={cn(
                                        'flex items-center gap-2 border-b-2 pb-3 text-base font-medium transition-colors',
                                        activeTab === tab.value
                                            ? 'border-foreground text-foreground'
                                            : 'border-transparent text-muted-foreground hover:text-foreground',
                                    )}
                                >
                                    {tab.label}
                                    {tab.count !== undefined && (
                                        <span className="rounded-full bg-muted px-1.5 text-xs font-medium text-muted-foreground tabular-nums">
                                            {tab.count}
                                        </span>
                                    )}
                                </button>
                            ))}
                        </nav>

                        {activeTab === 'problems' && problems && (
                            <ProblemsTab
                                organization={organization}
                                project={project}
                                problems={problems}
                                advisoriesSynced={
                                    advisorySyncStatus.lastSyncedAt !== null
                                }
                            />
                        )}
                        {activeTab === 'packages' && (
                            <PackagesTab
                                organization={organization}
                                packages={packages}
                            />
                        )}
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
