import { forwardRef } from 'react';
import { cn } from '@/src/lib/utils';

/** Shared checkbox — consistent accent + focus ring. Pairs with a text label. */
export const Checkbox = forwardRef(function Checkbox({ className, ...props }, ref) {
    return (
        <input
            type="checkbox"
            ref={ref}
            className={cn(
                'h-4 w-4 shrink-0 rounded border border-input accent-[#0d6b58] shadow-sm transition-colors focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-50',
                className
            )}
            {...props}
        />
    );
});
