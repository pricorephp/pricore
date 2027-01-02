import {
    CommandDialog,
    CommandEmpty,
    CommandGroup,
    CommandInput,
    CommandItem,
    CommandList,
} from '@/components/ui/command';
import { search } from '@/routes/organizations';
import { type SharedData } from '@/types';
import { router, usePage } from '@inertiajs/react';
import { defaultFilter } from 'cmdk';
import {
    AppWindow,
    ChartLine,
    GitBranch,
    Key,
    Lock,
    Package,
    Paintbrush,
    ShieldCheck,
    User,
    Users,
} from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';

const staticPages = [
    { name: 'Overview', href: '/', icon: ChartLine },
    { name: 'Profile', href: '/settings/profile', icon: User },
    { name: 'Password', href: '/settings/password', icon: Lock },
    { name: 'Appearance', href: '/settings/appearance', icon: Paintbrush },
    {
        name: 'Two-Factor Auth',
        href: '/settings/two-factor',
        icon: ShieldCheck,
    },
    {
        name: 'Git Providers',
        href: '/settings/git-credentials',
        icon: GitBranch,
    },
    { name: 'Tokens', href: '/settings/tokens', icon: Key },
    { name: 'Organizations', href: '/settings/organizations', icon: Users },
];

/**
 * The server already ranks packages and repositories (own packages before
 * mirrored ones), so they keep that order instead of cmdk's fuzzy score.
 * They are still hidden when they no longer match what is being typed.
 */
function keepServerOrder(
    value: string,
    search: string,
    keywords?: string[],
): number {
    const score = defaultFilter(value, search, keywords);

    if (/^(package|repository|project) /.test(value)) {
        return score > 0 ? 1 : 0;
    }

    return score;
}

export function CommandPalette({
    open,
    onOpenChange,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const page = usePage<SharedData>();
    const organizations = page.props.auth.organizations;
    const organizationSlug = page.url.match(/^\/organizations\/([^/?#]+)/)?.[1];
    const [query, setQuery] = useState('');
    const results = useOrganizationSearch(
        open ? organizationSlug : undefined,
        query,
    );
    const shown = query.trim() === '' ? page.props.recentlyVisited : results;
    const packages = shown?.packages ?? [];
    const repositories = shown?.repositories ?? [];
    // Recently visited pages don't include projects.
    const projects =
        shown && 'projects' in shown ? (shown as SearchResults).projects : [];

    const handleOpenChange = useCallback(
        (open: boolean) => {
            if (!open) {
                setQuery('');
            }
            onOpenChange(open);
        },
        [onOpenChange],
    );

    const navigate = useCallback(
        (href: string) => {
            handleOpenChange(false);
            router.visit(href);
        },
        [handleOpenChange],
    );

    return (
        <CommandDialog
            open={open}
            onOpenChange={handleOpenChange}
            filter={keepServerOrder}
        >
            <CommandInput
                placeholder="Search pages, organizations, packages..."
                value={query}
                onValueChange={setQuery}
            />
            <CommandList>
                <CommandEmpty>No results found.</CommandEmpty>

                {projects.length > 0 && (
                    <CommandGroup heading="Projects">
                        {projects.map((project) => (
                            <CommandItem
                                key={project.uuid}
                                value={`project ${project.uuid} ${project.name}`}
                                keywords={[project.name]}
                                onSelect={() =>
                                    navigate(
                                        `/organizations/${project.organizationSlug}/projects/${project.uuid}`,
                                    )
                                }
                            >
                                <AppWindow className="size-4 opacity-60" />
                                <span>{project.name}</span>
                            </CommandItem>
                        ))}
                    </CommandGroup>
                )}

                {repositories.length > 0 && (
                    <CommandGroup heading="Repositories">
                        {repositories.map((repo) => (
                            <CommandItem
                                key={repo.uuid}
                                value={`repository ${repo.uuid} ${repo.name}`}
                                keywords={[repo.name, repo.providerLabel]}
                                onSelect={() =>
                                    navigate(
                                        `/organizations/${repo.organizationSlug}/repositories/${repo.uuid}`,
                                    )
                                }
                            >
                                <GitBranch className="size-4 opacity-60" />
                                <span>{repo.name}</span>
                                <span className="ml-auto text-xs text-muted-foreground">
                                    {repo.providerLabel}
                                </span>
                            </CommandItem>
                        ))}
                    </CommandGroup>
                )}

                {packages.length > 0 && (
                    <CommandGroup heading="Packages">
                        {packages.map((pkg) => (
                            <CommandItem
                                key={pkg.uuid}
                                value={`package ${pkg.uuid} ${pkg.name}`}
                                keywords={[pkg.name, pkg.description ?? '']}
                                onSelect={() =>
                                    navigate(
                                        `/organizations/${pkg.organizationSlug}/packages/${pkg.uuid}`,
                                    )
                                }
                            >
                                <Package className="size-4 opacity-60" />
                                <span>{pkg.name}</span>
                            </CommandItem>
                        ))}
                    </CommandGroup>
                )}

                {organizations.length > 0 && (
                    <CommandGroup heading="Organizations">
                        {organizations.map((org) => (
                            <CommandItem
                                key={org.uuid}
                                onSelect={() =>
                                    navigate(`/organizations/${org.slug}`)
                                }
                            >
                                <Users className="size-4 opacity-60" />
                                <span>{org.name}</span>
                            </CommandItem>
                        ))}
                    </CommandGroup>
                )}

                <CommandGroup heading="Pages">
                    {staticPages.map((page) => (
                        <CommandItem
                            key={page.href}
                            onSelect={() => navigate(page.href)}
                        >
                            <page.icon className="size-4 opacity-60" />
                            <span>{page.name}</span>
                        </CommandItem>
                    ))}
                </CommandGroup>
            </CommandList>
        </CommandDialog>
    );
}

type SearchResults = App.Http.Data.SearchData;

function useOrganizationSearch(
    organizationSlug: string | undefined,
    query: string,
): SearchResults | null {
    const [results, setResults] = useState<SearchResults | null>(null);
    const term = query.trim();

    useEffect(() => {
        if (!organizationSlug || term === '') {
            return;
        }

        const controller = new AbortController();
        const timeout = setTimeout(async () => {
            try {
                const response = await fetch(
                    search.url(organizationSlug, { query: { query: term } }),
                    {
                        headers: { Accept: 'application/json' },
                        credentials: 'same-origin',
                        signal: controller.signal,
                    },
                );

                if (response.ok) {
                    setResults(await response.json());
                }
            } catch (e) {
                if (!(e instanceof DOMException && e.name === 'AbortError')) {
                    setResults(null);
                }
            }
        }, 150);

        return () => {
            clearTimeout(timeout);
            controller.abort();
        };
    }, [organizationSlug, term]);

    // Results of the previous term stay until the new ones arrive; the
    // palette filters them against the current input meanwhile.
    return organizationSlug && term !== '' ? results : null;
}
