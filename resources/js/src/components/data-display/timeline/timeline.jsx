import { cn } from '@/src/lib/utils';
import { formatDateTime } from '@/src/lib/formatters';

/**
 * Shared timeline — patient history, lab result flow, audit trails.
 * items: [{ id, title, description?, timestamp, icon?, status? }]
 */
export function Timeline({ items = [], className }) {
    return (
        <ol className={cn('relative space-y-4 border-l border-muted pl-6', className)}>
            {items.map((item) => (
                <li key={item.id} className="relative">
                    <span
                        className={cn(
                            'absolute -left-[31px] flex h-4 w-4 items-center justify-center rounded-full border-2 border-background',
                            item.status === 'critical' ? 'bg-destructive' : 'bg-primary'
                        )}
                    />
                    <p className="text-sm font-medium">{item.title}</p>
                    {item.description && (
                        <p className="text-sm text-muted-foreground">{item.description}</p>
                    )}
                    <time className="text-xs text-muted-foreground">
                        {formatDateTime(item.timestamp)}
                    </time>
                </li>
            ))}
        </ol>
    );
}
