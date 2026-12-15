import { cn } from '@/src/lib/utils';

/**
 * Compact inline metric — for clinical values (BP, temp) and
 * financial figures inside cards, headers and table cells.
 */
export function MetricCard({ label, value, unit, status = 'default', className }) {
    const statusColors = {
        default: 'text-foreground',
        normal: 'text-emerald-600',
        warning: 'text-amber-600',
        critical: 'text-destructive',
    };

    return (
        <div className={cn('rounded-lg border bg-card p-3', className)}>
            <p className="text-xs font-medium uppercase tracking-wide text-muted-foreground">
                {label}
            </p>
            <p className={cn('mt-1 text-xl font-semibold', statusColors[status])}>
                {value}
                {unit && <span className="ml-1 text-sm font-normal text-muted-foreground">{unit}</span>}
            </p>
        </div>
    );
}
