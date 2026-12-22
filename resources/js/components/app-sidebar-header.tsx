import { Breadcrumbs } from '@/components/breadcrumbs';
import { NavUser } from '@/components/nav-user';
import { SidebarTrigger } from '@/components/ui/sidebar';
import { useCommandPalette } from '@/hooks/use-command-palette';
import { type BreadcrumbItem as BreadcrumbItemType } from '@/types';
import { SearchIcon } from 'lucide-react';
import { useMemo } from 'react';

export function AppSidebarHeader({
    breadcrumbs = [],
}: {
    breadcrumbs?: BreadcrumbItemType[];
}) {
    const { setOpen } = useCommandPalette();
    const isMac = useMemo(
        () => navigator.platform.toUpperCase().includes('MAC'),
        [],
    );

    return (
        <header className="flex h-16 shrink-0 items-center justify-between gap-2 border-b px-4">
            <div className="flex min-w-0 items-center gap-2">
                <SidebarTrigger className="-ml-1 shrink-0 md:hidden" />
                <Breadcrumbs breadcrumbs={breadcrumbs} />
            </div>
            <div className="flex shrink-0 items-center gap-2 sm:gap-4">
                <button
                    type="button"
                    aria-label="Search"
                    onClick={() => setOpen(true)}
                    className="flex h-9.5 cursor-pointer items-center gap-2 rounded-lg border border-input bg-background px-3 text-muted-foreground transition-all duration-150 hover:bg-accent hover:text-accent-foreground active:scale-[0.98] lg:pr-2"
                >
                    <SearchIcon className="size-4" />
                    <span className="mr-1 hidden lg:inline">Search...</span>
                    <kbd className="pointer-events-none hidden rounded border bg-muted px-1.5 font-mono text-[11px] font-medium select-none lg:inline">
                        {isMac ? '⌘K' : 'Ctrl+K'}
                    </kbd>
                </button>
                <NavUser />
            </div>
        </header>
    );
}
