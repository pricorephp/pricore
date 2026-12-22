import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { ChevronDown } from 'lucide-react';
import { type ComponentType, type ReactNode } from 'react';

interface SettingsMobileNavProps {
    current?: {
        title: string;
        icon?: ComponentType<{ className?: string }> | null;
    };
    children: ReactNode;
}

export function SettingsMobileNav({
    current,
    children,
}: SettingsMobileNavProps) {
    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button
                    variant="outline"
                    className="h-10 w-full justify-start lg:hidden"
                >
                    {current?.icon && <current.icon className="size-4" />}
                    <span className="min-w-0 truncate">
                        {current?.title ?? 'Settings'}
                    </span>
                    <ChevronDown className="ml-auto size-4 opacity-60" />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent
                align="start"
                className="max-h-(--radix-dropdown-menu-content-available-height) w-(--radix-dropdown-menu-trigger-width) overflow-y-auto"
            >
                {children}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
