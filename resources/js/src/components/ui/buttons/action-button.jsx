import { Link } from '@inertiajs/react';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/src/components/ui/tooltips';
import { cn } from '@/src/lib/utils';

/** Shared row-action button — the icon-only 8×8 tooltip button used
 *  in every DataTable action column. `href` renders an Inertia link
 *  (add `external` for non-Inertia endpoints like file downloads),
 *  otherwise an onClick button; `destructive` tints for void/delete
 *  acts. The label is required — it's the tooltip + aria-label. */
export function ActionButton({ label, onClick, href, destructive, external, children }) {
    const cls = cn(
        'inline-flex h-8 w-8 items-center justify-center rounded-md border border-input bg-white text-muted-foreground shadow-sm transition-colors hover:bg-gray-50 hover:text-foreground',
        destructive && 'text-destructive hover:bg-destructive/10'
    );
    const control = href ? (
        external
            ? <a href={href} className={cls} aria-label={label}>{children}</a>
            : <Link href={href} className={cls} aria-label={label}>{children}</Link>
    ) : (
        <button type="button" onClick={onClick} className={cls} aria-label={label}>{children}</button>
    );

    return (
        <Tooltip delayDuration={0}>
            <TooltipTrigger asChild>{control}</TooltipTrigger>
            <TooltipContent>{label}</TooltipContent>
        </Tooltip>
    );
}
