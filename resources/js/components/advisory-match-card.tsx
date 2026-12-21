import { Badge } from '@/components/ui/badge';

type SecurityAdvisoryMatchData =
    App.Domains.Security.Contracts.Data.SecurityAdvisoryMatchData;

function explanation(match: SecurityAdvisoryMatchData): string {
    const { dependencyName, exposure, fixedIn } = match;

    if (!dependencyName) {
        return fixedIn
            ? `This version is vulnerable. Fixed in ${fixedIn}.`
            : 'This version is vulnerable, and no fixed version is known.';
    }

    if (exposure === 'affected') {
        return fixedIn
            ? `Only allows vulnerable versions of ${dependencyName}. Fixed in ${fixedIn}.`
            : `Only allows vulnerable versions of ${dependencyName}, and no fixed version is known.`;
    }

    if (exposure === 'development') {
        return `${dependencyName} is a development dependency, so installing this package does not install it.${fixedIn ? ` Fixed in ${fixedIn}.` : ''}`;
    }

    return fixedIn
        ? `Also allows fixed versions of ${dependencyName}. Projects are safe from ${fixedIn}.`
        : `Also allows newer versions of ${dependencyName}, but the advisory does not say which one has the fix.`;
}

const exposureLabels = {
    avoidable: 'Avoidable',
    development: 'Development only',
} as const;

export function AdvisoryMatchCard({
    match,
}: {
    match: SecurityAdvisoryMatchData;
}) {
    const { advisory, exposure } = match;
    const needsAction = exposure === 'affected' && !match.isDismissed;
    const isSevere =
        advisory.severity === 'critical' || advisory.severity === 'high';

    return (
        <div className="space-y-1.5 rounded-lg border p-3">
            {advisory.link ? (
                <a
                    href={advisory.link}
                    target="_blank"
                    rel="noopener noreferrer"
                    className="text-sm font-medium text-primary hover:underline"
                >
                    {advisory.title}
                </a>
            ) : (
                <span className="text-sm font-medium">{advisory.title}</span>
            )}
            <p className="text-sm text-muted-foreground">
                {explanation(match)}
            </p>
            <div className="flex flex-wrap items-center gap-1.5">
                {match.isDismissed && (
                    <Badge variant="outline">Dismissed</Badge>
                )}
                {exposure !== 'affected' && (
                    <Badge variant="outline">{exposureLabels[exposure]}</Badge>
                )}
                <Badge
                    variant={
                        needsAction && isSevere ? 'destructive' : 'secondary'
                    }
                    className="capitalize"
                >
                    {advisory.severity}
                </Badge>
                {advisory.cve && (
                    <Badge variant="outline">{advisory.cve}</Badge>
                )}
            </div>
        </div>
    );
}
