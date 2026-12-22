import { SettingsMobileNav } from '@/components/settings-mobile-nav';
import { Button } from '@/components/ui/button';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { Separator } from '@/components/ui/separator';
import { cn, isSameUrl, resolveUrl } from '@/lib/utils';
import { edit as editAppearance } from '@/routes/appearance';
import { edit } from '@/routes/profile';
import { gitCredentials, organizations, passkeys } from '@/routes/settings';
import { index as connectedAppsIndex } from '@/routes/settings/connected-apps';
import { index as tokensIndex } from '@/routes/settings/tokens';
import { show } from '@/routes/two-factor';
import { edit as editPassword } from '@/routes/user-password';
import { type NavItem, type SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/react';
import {
    Fingerprint,
    GitBranch,
    Key,
    Lock,
    Paintbrush,
    Plug,
    ShieldCheck,
    User,
    Users,
} from 'lucide-react';
import { type PropsWithChildren } from 'react';

const connectedAppsNavItem: NavItem = {
    title: 'Connected Apps',
    href: connectedAppsIndex(),
    icon: Plug,
};

const sidebarNavItems: NavItem[] = [
    {
        title: 'Profile',
        href: edit(),
        icon: User,
    },
    {
        title: 'Password',
        href: editPassword(),
        icon: Lock,
    },
    {
        title: 'Two-Factor Auth',
        href: show(),
        icon: ShieldCheck,
    },
    {
        title: 'Passkeys',
        href: passkeys(),
        icon: Fingerprint,
    },
    {
        title: 'Appearance',
        href: editAppearance(),
        icon: Paintbrush,
    },
    {
        title: 'Git Providers',
        href: gitCredentials(),
        icon: GitBranch,
    },
    {
        title: 'Access Tokens',
        href: tokensIndex(),
        icon: Key,
    },
    connectedAppsNavItem,
    {
        title: 'Organizations',
        href: organizations.url(),
        icon: Users,
    },
];

export default function SettingsLayout({ children }: PropsWithChildren) {
    const { mcpEnabled } = usePage<SharedData>().props;

    // When server-side rendering, we only render the layout on the client...
    if (typeof window === 'undefined') {
        return null;
    }

    const currentPath = window.location.pathname;
    const navItems = sidebarNavItems.filter(
        (item) => mcpEnabled || item !== connectedAppsNavItem,
    );
    const activeItem = navItems.find((item) =>
        isSameUrl(currentPath, item.href),
    );

    return (
        <div className="mx-auto w-full max-w-7xl min-w-0 space-y-6 p-4 sm:p-6">
            <div>
                <h1 className="mb-0.5 text-xl font-medium">
                    Personal Settings
                </h1>
                <p className="text-muted-foreground">
                    Manage your profile and account settings
                </p>
            </div>

            <Separator />

            <SettingsMobileNav current={activeItem}>
                {navItems.map((item) => (
                    <DropdownMenuItem
                        key={resolveUrl(item.href)}
                        asChild
                        className={cn(
                            'py-2',
                            item === activeItem && 'bg-accent',
                        )}
                    >
                        <Link href={item.href}>
                            {item.icon && <item.icon />}
                            {item.title}
                        </Link>
                    </DropdownMenuItem>
                ))}
            </SettingsMobileNav>

            <div className="flex flex-col gap-6 lg:flex-row lg:gap-12">
                <aside className="hidden w-48 shrink-0 lg:block">
                    <nav className="flex flex-col space-y-1">
                        {navItems.map((item, index) => (
                            <Button
                                key={`${resolveUrl(item.href)}-${index}`}
                                size="sm"
                                variant="ghost"
                                asChild
                                className={cn('w-full justify-start', {
                                    'bg-muted': isSameUrl(
                                        currentPath,
                                        item.href,
                                    ),
                                })}
                            >
                                <Link href={item.href}>
                                    {item.icon && (
                                        <item.icon className="h-4 w-4" />
                                    )}
                                    {item.title}
                                </Link>
                            </Button>
                        ))}
                    </nav>
                </aside>

                <div className="w-full min-w-0 flex-1">{children}</div>
            </div>
        </div>
    );
}
