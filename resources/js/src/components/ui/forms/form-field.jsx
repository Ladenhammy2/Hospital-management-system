import { cn } from '@/src/lib/utils';

/**
 * Shared form field wrapper — renders label, control, error and hint
 * in a consistent layout for every form in the system.
 */
export function FormField({ label, error, hint, required, className, children }) {
    return (
        <div className={cn('space-y-1.5', className)}>
            {label && (
                <label className="text-sm font-medium leading-none">
                    {label}
                    {required && <span className="ml-0.5 text-destructive">*</span>}
                </label>
            )}
            {children}
            {hint && !error && <p className="text-xs text-muted-foreground">{hint}</p>}
            {error && <p className="text-xs font-medium text-destructive">{error}</p>}
        </div>
    );
}
