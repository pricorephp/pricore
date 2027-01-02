import { Badge } from '@/components/ui/badge';

type AdvisorySeverity = App.Domains.Security.Contracts.Enums.AdvisorySeverity;

const variants: Record<
    AdvisorySeverity,
    {
        variant: 'destructive' | 'warning' | 'info' | 'secondary';
        className?: string;
        label: string;
    }
> = {
    critical: { variant: 'destructive', label: 'Critical' },
    high: {
        variant: 'warning',
        className:
            'bg-orange-500/10 text-orange-700 dark:bg-orange-500/15 dark:text-orange-400',
        label: 'High',
    },
    medium: { variant: 'warning', label: 'Medium' },
    low: { variant: 'info', label: 'Low' },
    unknown: { variant: 'secondary', label: 'Unknown severity' },
};

export function SeverityBadge({
    severity,
    count,
}: {
    severity: AdvisorySeverity;
    count?: number;
}) {
    if (count === 0) return null;

    const { variant, className, label } = variants[severity];

    return (
        <Badge variant={variant} className={className}>
            {count} {label}
        </Badge>
    );
}
