import {
    index,
    show,
} from '@/actions/App/Domains/Project/Http/Controllers/ProjectController';
import { EmptyState } from '@/components/empty-state';
import GitProviderIcon, {
    getProviderColor,
} from '@/components/git-provider-icon';
import HeadingSmall from '@/components/heading-small';
import ImportRepositoriesDialog from '@/components/import-repositories-dialog';
import { SeverityBadge } from '@/components/severity-badge';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { CardList } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useDebounce } from '@/hooks/use-debounce';
import { useOrganizationChannel } from '@/hooks/use-organization-channel';
import AppLayout from '@/layouts/app-layout';
import { advisorySyncWarning } from '@/lib/advisory-sync-warning';
import { createOrganizationBreadcrumb } from '@/lib/breadcrumbs';
import { Head, Link, router, usePage, usePoll } from '@inertiajs/react';
import { AppWindow, Plus, Search, TriangleAlert } from 'lucide-react';
import { DateTime } from 'luxon';
import { useEffect, useRef, useState } from 'react';

type OrganizationData =
    App.Domains.Organization.Contracts.Data.OrganizationData;
type ProjectData = App.Domains.Project.Contracts.Data.ProjectData;

interface ProjectsPageProps {
    organization: OrganizationData;
    projects: ProjectData[];
    hasProjects: boolean;
    search: string;
    searchError: string | null;
    canManageProjects: boolean;
    advisorySyncStatus: App.Domains.Security.Contracts.Data.AdvisorySyncStatusData;
    gitCredentials: App.Domains.Organization.Contracts.Data.GitCredentialData[];
    sshKeys: App.Domains.Organization.Contracts.Data.OrganizationSshKeyData[];
}

function ProjectStatus({ project }: { project: ProjectData }) {
    if (project.syncStatus === 'failed') {
        return <Badge variant="destructive">Can't be read</Badge>;
    }

    if (project.syncStatus === 'missing_lock_file') {
        return <Badge variant="warning">No lock file</Badge>;
    }

    if (!project.lastSyncedAt) {
        return (
            <Badge variant="secondary">
                <Spinner /> Reading lock file
            </Badge>
        );
    }

    return null;
}

function ProblemBadges({ project }: { project: ProjectData }) {
    const counts = project.problemCounts;

    if (!counts) return null;

    if (counts.total === 0) {
        return <Badge variant="success">No known vulnerabilities</Badge>;
    }

    return (
        <>
            {counts.malware > 0 && <Badge variant="destructive">Malware</Badge>}
            <SeverityBadge severity="critical" count={counts.critical} />
            <SeverityBadge severity="high" count={counts.high} />
            <SeverityBadge severity="medium" count={counts.medium} />
            <SeverityBadge severity="low" count={counts.low} />
            <SeverityBadge severity="unknown" count={counts.unknown} />
        </>
    );
}

function ProjectRow({
    organization,
    project,
}: {
    organization: OrganizationData;
    project: ProjectData;
}) {
    const hiddenMatches =
        project.matchedPackagesCount - project.matchedPackages.length;

    return (
        <Link
            href={show.url([organization.slug, project.uuid])}
            className="group flex items-center gap-4 px-4 py-3 transition-colors hover:bg-accent/50"
        >
            <GitProviderIcon
                provider={project.provider}
                className={`size-8 shrink-0 ${getProviderColor(project.provider)}`}
            />
            <div className="min-w-0 flex-1 space-y-1">
                <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                    <span className="truncate font-medium transition-colors group-hover:text-primary">
                        {project.name}
                    </span>
                    <span className="flex flex-wrap gap-1.5">
                        <ProjectStatus project={project} />
                        <ProblemBadges project={project} />
                    </span>
                </div>
                <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-muted-foreground">
                    {project.syncedBranch && (
                        <span>{project.syncedBranch}</span>
                    )}
                    {project.lockChangedAt && (
                        <span>
                            Lock file changed{' '}
                            {DateTime.fromISO(
                                project.lockChangedAt,
                            ).toRelative()}
                        </span>
                    )}
                    {project.problemCounts &&
                        project.problemCounts.updatable > 0 && (
                            <span>
                                {project.problemCounts.updatable} of{' '}
                                {project.problemCounts.total} can be updated now
                            </span>
                        )}
                </div>
                {project.matchedPackages.length > 0 && (
                    <div className="flex flex-wrap gap-x-4 gap-y-1 text-sm">
                        {project.matchedPackages.map((matched) => (
                            <span key={matched.name}>
                                {matched.name}{' '}
                                <span className="font-mono text-muted-foreground">
                                    {matched.version}
                                </span>
                            </span>
                        ))}
                        {hiddenMatches > 0 && (
                            <span className="text-muted-foreground">
                                and {hiddenMatches} more
                            </span>
                        )}
                    </div>
                )}
            </div>
        </Link>
    );
}

export default function Projects({
    organization,
    projects,
    hasProjects,
    search,
    searchError,
    canManageProjects,
    advisorySyncStatus,
    gitCredentials,
    sshKeys,
}: ProjectsPageProps) {
    const { auth } = usePage<{
        auth: { organizations: OrganizationData[] };
    }>().props;

    const [isImportOpen, setIsImportOpen] = useState(false);
    const [query, setQuery] = useState(search);
    const debouncedQuery = useDebounce(query, 300);
    const requestedQuery = useRef(search);

    useOrganizationChannel(organization.uuid, { page: 'projects' });

    // Reverb is optional, so also look by ourselves while something is going on.
    const isReading = projects.some(
        (project) => project.syncStatus === 'pending',
    );
    const { start, stop } = usePoll(
        4000,
        { only: ['projects'] },
        { autoStart: false },
    );
    useEffect(() => {
        if (isReading) start();
        else stop();
        // start and stop are new functions on every render.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [isReading]);

    useEffect(() => {
        if (requestedQuery.current === debouncedQuery) return;
        requestedQuery.current = debouncedQuery;

        router.get(
            index.url(organization.slug),
            debouncedQuery ? { search: debouncedQuery } : {},
            {
                only: ['projects', 'search', 'searchError'],
                preserveScroll: true,
                preserveState: true,
                replace: true,
            },
        );
    }, [debouncedQuery, organization.slug]);

    const breadcrumbs = [
        createOrganizationBreadcrumb(organization, auth.organizations),
        { title: 'Projects', href: index.url(organization.slug) },
    ];

    const warning = hasProjects
        ? advisorySyncWarning(
              advisorySyncStatus,
              organization.securityAuditsEnabled,
          )
        : null;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`Projects - ${organization.name}`} />

            <div className="mx-auto w-full max-w-7xl space-y-6 p-4 sm:p-6">
                <div className="flex flex-col items-start gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <HeadingSmall
                        title="Projects"
                        description="The applications that use your packages, and what they have installed"
                    />
                    {canManageProjects && hasProjects && (
                        <Button onClick={() => setIsImportOpen(true)}>
                            <Plus className="size-4" />
                            Add Projects
                        </Button>
                    )}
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

                {!hasProjects ? (
                    <EmptyState
                        icon={AppWindow}
                        title="No projects yet"
                        description={
                            canManageProjects
                                ? 'Add the applications that use your packages. Pricore reads their composer.lock and shows which packages are vulnerable and the command that fixes them.'
                                : 'An owner or admin can add the applications that use your packages. Pricore then shows which of their packages are vulnerable.'
                        }
                        action={
                            canManageProjects
                                ? {
                                      label: 'Add Your First Projects',
                                      onClick: () => setIsImportOpen(true),
                                  }
                                : undefined
                        }
                    />
                ) : (
                    <>
                        <div className="space-y-2">
                            <div className="relative">
                                <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
                                <Input
                                    type="search"
                                    aria-label="Search projects"
                                    placeholder="Search by project or installed package, such as monolog/monolog <3.0"
                                    value={query}
                                    onChange={(e) => setQuery(e.target.value)}
                                    className="pl-9"
                                />
                            </div>
                            {searchError && (
                                <p className="text-sm text-destructive">
                                    {searchError}
                                </p>
                            )}
                        </div>

                        {projects.length > 0 ? (
                            <CardList>
                                {projects.map((project) => (
                                    <ProjectRow
                                        key={project.uuid}
                                        organization={organization}
                                        project={project}
                                    />
                                ))}
                            </CardList>
                        ) : (
                            !searchError && (
                                <EmptyState
                                    icon={Search}
                                    title="No projects found"
                                    description={`No project matches "${search}" or has it installed.`}
                                />
                            )
                        )}
                    </>
                )}

                {canManageProjects && (
                    <ImportRepositoriesDialog
                        organizationSlug={organization.slug}
                        isOpen={isImportOpen}
                        onClose={() => setIsImportOpen(false)}
                        configuredProviders={[
                            ...new Set(
                                gitCredentials.map(
                                    (credential) => credential.provider,
                                ),
                            ),
                        ]}
                        gitCredentials={gitCredentials}
                        purpose="projects"
                        sshKeys={sshKeys}
                    />
                )}
            </div>
        </AppLayout>
    );
}
