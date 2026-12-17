import { Badge } from '@/src/components/ui/badges';

const PRIORITY_VARIANTS = {
    emergency: 'destructive',
    urgent: 'warning',
    routine: 'secondary',
};

/** B4.2 — shared colour vocabulary for triage priority: emergency
 *  red, urgent amber, routine grey. null = not yet assessed. */
export function PriorityBadge({ priority, className }) {
    if (!priority) return null;
    return (
        <Badge variant={PRIORITY_VARIANTS[priority] || 'outline'} className={className}>
            {priority}
        </Badge>
    );
}
