import { Inbox } from 'lucide-react';

/** Shared empty state — every table/list uses this when there's no data. */
export function EmptyState({ icon: Icon = Inbox, title = 'No records found', description, action }) {
    return (
        <div className="flex h-40 flex-col items-center justify-center gap-2 text-center">
            <Icon className="h-8 w-8 text-muted-foreground/50" />
            <p className="font-medium text-muted-foreground">{title}</p>
            {description && <p className="max-w-sm text-sm text-muted-foreground/70">{description}</p>}
            {action}
        </div>
    );
}
