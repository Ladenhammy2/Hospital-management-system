import * as TooltipPrimitive from '@radix-ui/react-tooltip';
import { forwardRef } from 'react';
import { cn } from '@/src/lib/utils';

export const Tooltip = TooltipPrimitive.Root;
export const TooltipTrigger = TooltipPrimitive.Trigger;

export const TooltipContent = forwardRef(function TooltipContent(
    { className, sideOffset = 4, ...props },
    ref
) {
    return (
        <TooltipPrimitive.Portal>
            <TooltipPrimitive.Content
                ref={ref}
                sideOffset={sideOffset}
                className={cn(
                    'z-50 rounded-md bg-primary px-3 py-1.5 text-xs text-primary-foreground animate-in fade-in-0',
                    className
                )}
                {...props}
            />
        </TooltipPrimitive.Portal>
    );
});

/** Wrap the app once — see app-layout. */
export function TooltipProvider({ children }) {
    return (
        <TooltipPrimitive.Provider delayDuration={200}>
            {children}
        </TooltipPrimitive.Provider>
    );
}
