import { Card, CardContent, CardHeader, CardTitle } from '@/src/components/ui/cards';
import { formatDateTime } from '@/src/lib/formatters';

/**
 * Shared activity feed — dashboard widgets for recent events.
 * items: [{ id, actor, action, subject?, timestamp }]
 */
export function ActivityFeed({ title = 'Recent Activity', items = [] }) {
    return (
        <Card>
            <CardHeader>
                <CardTitle className="text-base">{title}</CardTitle>
            </CardHeader>
            <CardContent>
                <ul className="space-y-3">
                    {items.map((item) => (
                        <li key={item.id} className="flex items-start justify-between gap-3 text-sm">
                            <div>
                                <span className="font-medium">{item.actor}</span>{' '}
                                <span className="text-muted-foreground">{item.action}</span>{' '}
                                {item.subject && <span className="font-medium">{item.subject}</span>}
                            </div>
                            <time className="shrink-0 text-xs text-muted-foreground">
                                {formatDateTime(item.timestamp)}
                            </time>
                        </li>
                    ))}
                    {!items.length && (
                        <li className="text-sm text-muted-foreground">No recent activity.</li>
                    )}
                </ul>
            </CardContent>
        </Card>
    );
}
