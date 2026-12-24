import { CopyButton } from '@/components/copy-button';
import { cn } from '@/lib/utils';

/**
 * A command to copy. Wraps instead of truncating, so that what is copied is
 * also what is shown.
 */
export function CommandLine({
    command,
    className,
}: {
    command: string;
    className?: string;
}) {
    return (
        <div
            className={cn(
                'flex items-start gap-2 rounded-md border bg-surface-inset py-1.5 pr-1.5 pl-3',
                className,
            )}
        >
            <code className="min-w-0 flex-1 py-0.5 font-mono text-sm wrap-anywhere">
                {command}
            </code>
            <CopyButton text={command} />
        </div>
    );
}
