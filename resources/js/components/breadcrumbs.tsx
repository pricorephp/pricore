import { Badge } from '@/components/ui/badge';
import {
    Breadcrumb,
    BreadcrumbItem,
    BreadcrumbLink,
    BreadcrumbList,
    BreadcrumbPage,
    BreadcrumbSeparator,
} from '@/components/ui/breadcrumb';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { cn } from '@/lib/utils';
import { type BreadcrumbItem as BreadcrumbItemType } from '@/types';
import { Link, router } from '@inertiajs/react';
import { ChevronDown, Plus } from 'lucide-react';
import { Fragment, useState } from 'react';

function hasDropdown(item: BreadcrumbItemType): item is BreadcrumbItemType & {
    dropdown: NonNullable<BreadcrumbItemType['dropdown']>;
} {
    return 'dropdown' in item && item.dropdown !== undefined;
}

export function Breadcrumbs({
    breadcrumbs,
}: {
    breadcrumbs: BreadcrumbItemType[];
}) {
    const hasSwitcher = breadcrumbs.some(hasDropdown);

    return (
        <>
            {breadcrumbs.length > 0 && (
                <Breadcrumb className="min-w-0">
                    <BreadcrumbList className="flex-nowrap">
                        {breadcrumbs.map((item, index) => {
                            const isLast = index === breadcrumbs.length - 1;
                            // Phones have room for two items: the current page and the
                            // switcher, or its parent when there is no switcher.
                            const isCollapsed =
                                !isLast &&
                                (hasSwitcher
                                    ? !hasDropdown(item)
                                    : index < breadcrumbs.length - 2);
                            return (
                                <Fragment key={index}>
                                    <BreadcrumbItem
                                        className={cn(
                                            'min-w-0',
                                            // The parent gives way before the current page does.
                                            !isLast &&
                                                'min-w-16 shrink-[99999] sm:min-w-0 sm:shrink',
                                            isCollapsed &&
                                                'hidden sm:inline-flex',
                                        )}
                                    >
                                        {hasDropdown(item) ? (
                                            <BreadcrumbDropdown
                                                item={item}
                                                isLast={isLast}
                                            />
                                        ) : isLast ? (
                                            <BreadcrumbPage className="truncate">
                                                {item.title}
                                            </BreadcrumbPage>
                                        ) : (
                                            <BreadcrumbLink
                                                asChild
                                                className="truncate"
                                            >
                                                <Link href={item.href}>
                                                    {item.title}
                                                </Link>
                                            </BreadcrumbLink>
                                        )}
                                    </BreadcrumbItem>
                                    {!isLast && (
                                        <BreadcrumbSeparator
                                            className={cn(
                                                'shrink-0',
                                                isCollapsed &&
                                                    'hidden sm:block',
                                            )}
                                        />
                                    )}
                                </Fragment>
                            );
                        })}
                    </BreadcrumbList>
                </Breadcrumb>
            )}
        </>
    );
}

interface BreadcrumbDropdownProps {
    item: BreadcrumbItemType & {
        dropdown: NonNullable<BreadcrumbItemType['dropdown']>;
    };
    isLast: boolean;
}

function BreadcrumbDropdown({ item, isLast }: BreadcrumbDropdownProps) {
    const [actionDialogOpen, setActionDialogOpen] = useState(false);
    const ActionDialog = item.dropdown.action?.dialog;
    const activeBadge = item.dropdown.items.find((i) => i.active)?.badge;

    return (
        <>
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <button
                        className={cn(
                            '-mx-1 flex min-w-0 items-center gap-1 rounded-md px-1.5 py-0.5',
                            'hover:bg-accent hover:text-accent-foreground',
                            'focus:outline-none focus-visible:ring-2 focus-visible:ring-ring',
                            'transition-colors',
                            'font-medium',
                            isLast
                                ? 'text-foreground'
                                : 'text-muted-foreground hover:text-foreground',
                        )}
                    >
                        <span className="truncate">{item.title}</span>
                        {activeBadge && (
                            <Badge
                                variant="secondary"
                                className="hidden sm:inline-flex"
                            >
                                {activeBadge}
                            </Badge>
                        )}
                        <ChevronDown className="size-3 shrink-0 opacity-60" />
                    </button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="start" className="min-w-48">
                    {item.dropdown.items.map((dropdownItem) => (
                        <DropdownMenuItem
                            key={dropdownItem.id}
                            onClick={() => router.visit(dropdownItem.href)}
                            className={cn(
                                'flex items-center justify-between gap-4',
                                dropdownItem.active && 'bg-accent',
                            )}
                        >
                            {dropdownItem.title}
                            {dropdownItem.badge && (
                                <Badge variant="secondary">
                                    {dropdownItem.badge}
                                </Badge>
                            )}
                        </DropdownMenuItem>
                    ))}
                    {item.dropdown.action && (
                        <>
                            <DropdownMenuSeparator />
                            <DropdownMenuItem
                                onClick={() => setActionDialogOpen(true)}
                            >
                                <Plus className="size-4" />
                                {item.dropdown.action.label}
                            </DropdownMenuItem>
                        </>
                    )}
                </DropdownMenuContent>
            </DropdownMenu>
            {ActionDialog && (
                <ActionDialog
                    isOpen={actionDialogOpen}
                    onClose={() => setActionDialogOpen(false)}
                />
            )}
        </>
    );
}
