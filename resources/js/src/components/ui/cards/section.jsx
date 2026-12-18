import { cn } from '@/src/lib/utils';
import { Badge } from '@/src/components/ui/badges';

/**
 * Shared titled card section — the standard white panel every page uses
 * to group related content. Replaces per-page `Section` definitions and
 * inlined `rounded-lg border bg-white p-6 shadow-sm` shells.
 *
 * title        — heading text (omit for a bare card)
 * icon         — Lucide component rendered before the title
 * count        — number badge next to the title
 * description  — muted subtitle under the title
 * actions      — right-aligned header content (buttons, links, badges)
 * empty        — text shown when children is null/undefined
 * grid         — wrap children in the standard responsive field grid
 *                (true = sm:grid-cols-2, or a cols string e.g. 'sm:grid-cols-3')
 * className    — merged over the shell (e.g. danger tint, stretch)
 */
export function Section({ title, icon: Icon, count, description, actions, empty, grid, className, children, ...props }) {
    return (
        <section className={cn('rounded-lg border bg-white p-6 shadow-sm', className)} {...props}>
            {(title || actions) && (
                <div className="mb-4 flex items-start justify-between gap-4">
                    <div className="min-w-0">
                        <h2 className="flex items-center gap-2 text-sm font-semibold">
                            {Icon && <Icon className="h-4 w-4 shrink-0 text-teal-600" />}
                            {title}
                            {count != null && <Badge variant="outline" className="text-[10px]">{count}</Badge>}
                        </h2>
                        {description && <p className="mt-0.5 text-xs text-muted-foreground">{description}</p>}
                    </div>
                    {actions && <div className="flex shrink-0 items-center gap-1.5">{actions}</div>}
                </div>
            )}
            {children == null
                ? <p className="text-xs text-muted-foreground">{empty}</p>
                : grid
                    ? <div className={cn('grid grid-cols-1 gap-4', grid === true ? 'sm:grid-cols-2' : grid)}>{children}</div>
                    : children}
        </section>
    );
}
