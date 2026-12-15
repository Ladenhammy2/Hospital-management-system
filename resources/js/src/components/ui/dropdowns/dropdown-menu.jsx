import * as DropdownPrimitive from '@radix-ui/react-dropdown-menu';
import { forwardRef } from 'react';
import { cn } from '@/src/lib/utils';

export const DropdownMenu = DropdownPrimitive.Root;
export const DropdownMenuTrigger = DropdownPrimitive.Trigger;
export const DropdownMenuGroup = DropdownPrimitive.Group;

export const DropdownMenuContent = forwardRef(function DropdownMenuContent(
    { className, sideOffset = 4, ...props },
    ref
) {
    return (
        <DropdownPrimitive.Portal>
            <DropdownPrimitive.Content
                ref={ref}
                sideOffset={sideOffset}
                className={cn(
                    'z-50 min-w-[8rem] overflow-hidden rounded-md border bg-popover p-1 text-popover-foreground shadow-md data-[state=open]:animate-in data-[state=open]:fade-in-0',
                    className
                )}
                {...props}
            />
        </DropdownPrimitive.Portal>
    );
});

export const DropdownMenuItem = forwardRef(function DropdownMenuItem(
    { className, inset, ...props },
    ref
) {
    return (
        <DropdownPrimitive.Item
            ref={ref}
            className={cn(
                'relative flex cursor-pointer select-none items-center gap-2 rounded-sm px-2 py-1.5 text-sm outline-none transition-colors focus:bg-accent focus:text-accent-foreground data-[disabled]:pointer-events-none data-[disabled]:opacity-50',
                inset && 'pl-8',
                className
            )}
            {...props}
        />
    );
});

export const DropdownMenuLabel = forwardRef(function DropdownMenuLabel(
    { className, ...props },
    ref
) {
    return (
        <DropdownPrimitive.Label
            ref={ref}
            className={cn('px-2 py-1.5 text-sm font-semibold', className)}
            {...props}
        />
    );
});

export const DropdownMenuSeparator = forwardRef(function DropdownMenuSeparator(
    { className, ...props },
    ref
) {
    return (
        <DropdownPrimitive.Separator
            ref={ref}
            className={cn('-mx-1 my-1 h-px bg-muted', className)}
            {...props}
        />
    );
});
