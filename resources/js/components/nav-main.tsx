import { NavQuickMenu } from '@/components/nav-quick-menu';
import { useSidebar } from '@/components/ui/sidebar';
import { cn, resolveUrl } from '@/lib/utils';
import { type NavItem } from '@/types';
import { Link, usePage, type InertiaLinkProps } from '@inertiajs/react';
import { Fragment } from 'react';

export function NavMain({ items = [] }: { items?: NavItem[] }) {
    const page = usePage();
    const { setOpenMobile } = useSidebar();

    const isActive = (href: NonNullable<InertiaLinkProps['href']>) => {
        const resolvedHref = resolveUrl(href);
        const currentUrl = page.url;

        // Exact match
        if (currentUrl === resolvedHref) {
            return true;
        }

        // For organization overview, only match exact URL (not sub-pages)
        if (resolvedHref.match(/^\/organizations\/[^/]+$/)) {
            return currentUrl === resolvedHref;
        }

        // For settings routes, match any settings sub-route
        const settingsMatch = resolvedHref.match(
            /^(\/organizations\/[^/]+\/settings)\//,
        );
        if (settingsMatch) {
            const settingsBase = settingsMatch[1];
            return currentUrl.startsWith(settingsBase + '/');
        }

        // For other routes, use startsWith
        return currentUrl.startsWith(resolvedHref);
    };

    return (
        <nav className="flex flex-col gap-1 px-2">
            {items.map((item) => {
                const active = isActive(item.href);
                const link = (
                    <Link
                        href={item.href}
                        onClick={() => setOpenMobile(false)}
                        className={cn(
                            'flex items-center gap-3 rounded-md px-3 py-2.5 transition-colors md:flex-col md:gap-1 md:px-2 md:text-center',
                            'font-medium text-sidebar-foreground/70 hover:bg-sidebar-accent hover:text-sidebar-accent-foreground',
                            active &&
                                'bg-sidebar-accent text-sidebar-accent-foreground',
                        )}
                    >
                        {item.icon && (
                            <item.icon
                                className={cn(
                                    'size-5',
                                    active && 'text-primary',
                                )}
                                strokeWidth={active ? 2.25 : 1.75}
                            />
                        )}
                        <span className="leading-tight md:text-[10px]">
                            {item.title}
                        </span>
                    </Link>
                );

                return item.quickMenu ? (
                    <NavQuickMenu
                        key={item.title}
                        kind={item.quickMenu}
                        href={resolveUrl(item.href)}
                    >
                        {link}
                    </NavQuickMenu>
                ) : (
                    <Fragment key={item.title}>{link}</Fragment>
                );
            })}
        </nav>
    );
}
