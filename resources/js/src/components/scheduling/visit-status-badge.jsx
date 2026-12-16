import { Badge } from '@/src/components/ui/badges';

const STATUS_VARIANTS = {
    waiting_triage: 'secondary',
    in_triage: 'info',
    waiting_doctor: 'secondary',
    in_consultation: 'warning',
    completed: 'success',
    cancelled: 'destructive',
};

/** B3.x — shared colour vocabulary for visit queue-stage statuses. */
export function VisitStatusBadge({ status }) {
    return (
        <Badge variant={STATUS_VARIANTS[status] || 'secondary'}>
            {(status || '').replace(/_/g, ' ')}
        </Badge>
    );
}
