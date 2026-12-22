import { SettingsMobileNav } from '@/components/settings-mobile-nav';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
} from '@/components/ui/dropdown-menu';
import { Separator } from '@/components/ui/separator';
import AppLayout from '@/layouts/app-layout';
import { createOrganizationBreadcrumb } from '@/lib/breadcrumbs';
import { cn } from '@/lib/utils';
import { Link, usePage } from '@inertiajs/react';
import {
    ArrowRight,
    Bell,
    Building,
    Copy,
    CreditCard,
    FileText,
    Fingerprint,
    Globe,
    Key,
    KeyRound,
    Layers,
    Lock,
    Mail,
    Plug,
    ScrollText,
    Settings,
    ShieldAlert,
    ShieldCheck,
    Users,
    UsersRound,
} from 'lucide-react';
import { Fragment, type PropsWithChildren, useMemo } from 'react';

type OrganizationData =
    App.Domains.Organization.Contracts.Data.OrganizationData;
type NavigationItemData =
    App.Domains.Organization.Contracts.Data.OrganizationSettingsNavigationItemData;

// Icons that settings pages added by installed packages can use, by lucide name.
const navigationIcons: Record<
    string,
    React.ComponentType<{ className?: string }>
> = {
    bell: Bell,
    building: Building,
    'credit-card': CreditCard,
    'file-text': FileText,
    fingerprint: Fingerprint,
    globe: Globe,
    key: Key,
    'key-round': KeyRound,
    layers: Layers,
    lock: Lock,
    mail: Mail,
    plug: Plug,
    'scroll-text': ScrollText,
    settings: Settings,
    'shield-alert': ShieldAlert,
    'shield-check': ShieldCheck,
    users: Users,
    'users-round': UsersRound,
};

interface SidebarNavItem {
    title: string;
    href: string;
    icon: React.ComponentType<{ className?: string }>;
    badge?: string | null;
}

interface SidebarNavGroup {
    label: string;
    items: SidebarNavItem[];
}

function SettingsContent({ children }: PropsWithChildren) {
    const page = usePage<{
        organization: OrganizationData;
        organizationSettingsNavigation?: NavigationItemData[];
    }>();
    const { organization, organizationSettingsNavigation = [] } = page.props;
    const currentPath = page.url.split('?')[0];

    const sidebarNavGroups: SidebarNavGroup[] = useMemo(() => {
        if (!organization) return [];

        const base = `/organizations/${organization.slug}/settings`;

        const groups: SidebarNavGroup[] = [
            {
                label: 'Organization',
                items: [
                    {
                        title: 'General',
                        href: `${base}/general`,
                        icon: Settings,
                    },
                    { title: 'Members', href: `${base}/members`, icon: Users },
                ],
            },
            {
                label: 'Registry',
                items: [
                    {
                        title: 'Access Tokens',
                        href: `${base}/tokens`,
                        icon: Key,
                    },
                    {
                        title: 'SSH Keys',
                        href: `${base}/ssh-keys`,
                        icon: KeyRound,
                    },
                    {
                        title: 'Registry Mirrors',
                        href: `${base}/mirrors`,
                        icon: Copy,
                    },
                ],
            },
            {
                label: 'Security',
                items: [
                    {
                        title: 'Security',
                        href: `${base}/security`,
                        icon: ShieldAlert,
                    },
                ],
            },
        ];

        for (const item of organizationSettingsNavigation) {
            let group = groups.find((g) => g.label === item.group);

            if (!group) {
                group = { label: item.group, items: [] };
                groups.push(group);
            }

            group.items.push({
                title: item.title,
                href: item.href,
                icon: navigationIcons[item.icon] ?? Settings,
                badge: item.badge,
            });
        }

        return groups;
    }, [organization, organizationSettingsNavigation]);

    if (!organization) {
        return null;
    }

    const isActive = (item: SidebarNavItem) =>
        currentPath === item.href || currentPath.startsWith(`${item.href}/`);

    const activeItem = sidebarNavGroups
        .flatMap((group) => group.items)
        .find(isActive);

    const hasBadges = sidebarNavGroups.some((group) =>
        group.items.some((item) => item.badge),
    );

    return (
        <div className="mx-auto w-full max-w-7xl min-w-0 space-y-6 p-4 sm:p-6">
            <div>
                <h1 className="mb-0.5 text-xl font-medium">
                    Organization Settings
                </h1>
                <p className="text-muted-foreground">
                    Manage {organization.name} settings and preferences
                </p>
            </div>

            <Separator />

            <SettingsMobileNav current={activeItem}>
                {sidebarNavGroups.map((group) => (
                    <Fragment key={group.label}>
                        <DropdownMenuLabel className="text-xs text-muted-foreground">
                            {group.label}
                        </DropdownMenuLabel>
                        {group.items.map((item) => (
                            <DropdownMenuItem
                                key={item.href}
                                asChild
                                className={cn(
                                    'py-2',
                                    isActive(item) && 'bg-accent',
                                )}
                            >
                                <Link href={item.href}>
                                    <item.icon />
                                    {item.title}
                                    {item.badge && (
                                        <Badge
                                            variant="outline"
                                            className="ml-auto text-[10px]"
                                        >
                                            {item.badge}
                                        </Badge>
                                    )}
                                </Link>
                            </DropdownMenuItem>
                        ))}
                    </Fragment>
                ))}
                <DropdownMenuSeparator />
                <DropdownMenuItem asChild className="py-2">
                    <Link href="/settings/profile">
                        <ArrowRight />
                        Personal Settings
                    </Link>
                </DropdownMenuItem>
            </SettingsMobileNav>

            <div className="flex flex-col gap-6 lg:flex-row lg:gap-12">
                <aside
                    className={cn(
                        'hidden shrink-0 lg:block',
                        hasBadges ? 'lg:w-60' : 'lg:w-48',
                    )}
                >
                    <nav className="flex flex-col space-y-6">
                        {sidebarNavGroups.map((group) => (
                            <div key={group.label}>
                                <p className="mb-1 px-3 text-xs font-medium tracking-wide text-muted-foreground uppercase">
                                    {group.label}
                                </p>
                                <div className="flex flex-col gap-1">
                                    {group.items.map((item) => {
                                        return (
                                            <Button
                                                key={item.href}
                                                size="sm"
                                                variant="ghost"
                                                asChild
                                                className={cn(
                                                    'w-full justify-start',
                                                    {
                                                        'bg-muted':
                                                            isActive(item),
                                                    },
                                                )}
                                            >
                                                <Link href={item.href}>
                                                    <item.icon className="h-4 w-4" />
                                                    <span className="min-w-0 truncate">
                                                        {item.title}
                                                    </span>
                                                    {item.badge && (
                                                        <Badge
                                                            variant="outline"
                                                            className="ml-auto shrink-0 text-[10px]"
                                                        >
                                                            {item.badge}
                                                        </Badge>
                                                    )}
                                                </Link>
                                            </Button>
                                        );
                                    })}
                                </div>
                            </div>
                        ))}
                    </nav>

                    <Separator className="my-4" />

                    <Button
                        size="sm"
                        variant="ghost"
                        asChild
                        className="w-full justify-start"
                    >
                        <Link href="/settings/profile">
                            <ArrowRight className="h-4 w-4" />
                            Personal Settings
                        </Link>
                    </Button>
                </aside>

                <div className="w-full min-w-0 flex-1">{children}</div>
            </div>
        </div>
    );
}

const settingsPageTitles: Record<string, string> = {
    general: 'General',
    members: 'Members',
    tokens: 'Access Tokens',
    'ssh-keys': 'SSH Keys',
    mirrors: 'Registry Mirrors',
    security: 'Security',
};

function OrganizationSettingsLayoutWrapper({ children }: PropsWithChildren) {
    const page = usePage<{
        organization: OrganizationData;
        auth: { organizations: OrganizationData[] };
        organizationSettingsNavigation?: NavigationItemData[];
    }>();
    const {
        organization,
        auth,
        organizationSettingsNavigation = [],
    } = page.props;
    const currentUrl = page.url;

    const breadcrumbs = useMemo(() => {
        if (!organization) return [];

        const settingsBase = `/organizations/${organization.slug}/settings/general`;
        const currentPath = currentUrl.split('?')[0];
        const pageSlug = currentPath.split('/').pop() ?? '';
        const navigationItem = organizationSettingsNavigation.find(
            (item) =>
                currentPath === item.href ||
                currentPath.startsWith(`${item.href}/`),
        );
        const pageTitle =
            navigationItem?.title ?? settingsPageTitles[pageSlug] ?? 'Settings';

        const items = [
            createOrganizationBreadcrumb(organization, auth.organizations),
            {
                title: 'Settings',
                href: settingsBase,
            },
            {
                title: pageTitle,
                href: currentUrl,
            },
        ];

        return items;
    }, [
        organization,
        auth.organizations,
        currentUrl,
        organizationSettingsNavigation,
    ]);

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <SettingsContent>{children}</SettingsContent>
        </AppLayout>
    );
}

export default function OrganizationSettingsLayout({
    children,
}: PropsWithChildren) {
    return <SettingsContent>{children}</SettingsContent>;
}

export const withOrganizationSettingsLayout = (page: React.ReactNode) => (
    <OrganizationSettingsLayoutWrapper>
        {page}
    </OrganizationSettingsLayoutWrapper>
);
