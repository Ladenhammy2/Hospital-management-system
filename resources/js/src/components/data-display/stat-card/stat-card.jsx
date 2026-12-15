import { ArrowDownRight, ArrowUpRight } from 'lucide-react';
import { cn } from '@/src/lib/utils';

/**
 * Shared dashboard stat card — icon badge, value and trend chip.
 * variant 'dark' renders the filled primary card (first card in a row).
 * Format `value` with the shared formatters before passing it in.
 */
export function StatCard({
    title,
    value,
    icon: Icon,
    iconClass = 'bg-emerald-50 text-emerald-600',
    trend,
    trendLabel = 'from last week',
    variant = 'default',
    className,
}) {
    const dark = variant === 'dark';

    return (
        <div
            className={cn(
                'rounded-2xl p-5 shadow-sm',
                dark ? 'bg-[#0d5c4d] text-white' : 'bg-white dark:bg-card',
                className
            )}
        >
            <div className="flex items-center gap-3">
                {Icon && (
                    <span
                        className={cn(
                            'flex h-10 w-10 items-center justify-center rounded-xl',
                            dark ? 'bg-white/15 text-white' : iconClass
                        )}
                    >
                        <Icon className="h-5 w-5" />
                    </span>
                )}
                <p
                    className={cn(
                        'text-sm font-medium',
                        dark ? 'text-white/90' : 'text-muted-foreground'
                    )}
                >
                    {title}
                </p>
            </div>
            <div className="mt-4 flex items-end justify-between gap-2">
                <p className="text-2xl font-bold tracking-tight">{value}</p>
                {trend != null && (
                    <span
                        className={cn(
                            'flex items-center gap-0.5 text-xs font-medium',
                            dark
                                ? 'text-white/80'
                                : trend >= 0
                                  ? 'text-emerald-600'
                                  : 'text-red-500'
                        )}
                    >
                        {trend >= 0 ? (
                            <ArrowUpRight className="h-3.5 w-3.5" />
                        ) : (
                            <ArrowDownRight className="h-3.5 w-3.5" />
                        )}
                        {Math.abs(trend)}% {trendLabel}
                    </span>
                )}
            </div>
        </div>
    );
}
