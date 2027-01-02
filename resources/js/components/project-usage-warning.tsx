import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { TriangleAlert } from 'lucide-react';

const NAMES_SHOWN = 5;

/**
 * Names the projects that can no longer run composer install after a deletion.
 */
export function ProjectUsageWarning({
    projectNames,
    subject,
}: {
    projectNames: string[];
    subject: 'this package' | 'this version' | 'packages from this repository';
}) {
    if (projectNames.length === 0) return null;

    const names = projectNames.slice(0, NAMES_SHOWN);
    const rest = projectNames.length - names.length;

    return (
        <Alert>
            <TriangleAlert className="text-amber-500" />
            <AlertTitle>
                {projectNames.length}{' '}
                {projectNames.length === 1 ? 'project uses' : 'projects use'}{' '}
                {subject}
            </AlertTitle>
            <AlertDescription>
                <p>
                    <span className="font-medium text-foreground">
                        {names.join(', ')}
                        {rest > 0 && ` and ${rest} more`}
                    </span>{' '}
                    {projectNames.length === 1 ? 'has' : 'have'} it in
                    composer.lock. Running composer install there fails once it
                    is deleted.
                </p>
            </AlertDescription>
        </Alert>
    );
}
