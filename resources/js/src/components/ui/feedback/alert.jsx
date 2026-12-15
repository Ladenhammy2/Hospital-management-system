import { cva } from 'class-variance-authority';
import { AlertCircle, AlertTriangle, CheckCircle2, Info } from 'lucide-react';
import { cn } from '@/src/lib/utils';

const alertVariants = cva('relative w-full rounded-lg border px-4 py-3 text-sm flex gap-3', {
    variants: {
        variant: {
            default: 'bg-background text-foreground',
            info: 'border-blue-200 bg-blue-50 text-blue-900 dark:border-blue-800 dark:bg-blue-950 dark:text-blue-100',
            success: 'border-emerald-200 bg-emerald-50 text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950 dark:text-emerald-100',
            warning: 'border-amber-200 bg-amber-50 text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100',
            destructive: 'border-destructive/50 text-destructive dark:border-destructive',
        },
    },
    defaultVariants: { variant: 'default' },
});

const icons = {
    default: Info,
    info: Info,
    success: CheckCircle2,
    warning: AlertTriangle,
    destructive: AlertCircle,
};

/** Shared inline alert for form errors, warnings and confirmations. */
export function Alert({ className, variant = 'default', title, children, ...props }) {
    const Icon = icons[variant] || Info;
    return (
        <div className={cn(alertVariants({ variant }), className)} role="alert" {...props}>
            <Icon className="h-4 w-4 mt-0.5 shrink-0" />
            <div>
                {title && <h5 className="mb-1 font-medium leading-none">{title}</h5>}
                <div className="text-sm [&_p]:leading-relaxed">{children}</div>
            </div>
        </div>
    );
}
