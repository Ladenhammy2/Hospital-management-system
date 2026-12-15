import { Badge } from '@/src/components/ui/badges';

const STATUS_VARIANTS = {
    scheduled: 'secondary',
    checked_in: 'info',
    in_consultation: 'warning',
    completed: 'success',
    cancelled: 'destructive',
    no_show: 'outline',
};

export function AppointmentStatusBadge({ status }) {
    return (
        <Badge variant={STATUS_VARIANTS[status] || 'secondary'}>
            {(status || '').replace(/_/g, ' ')}
        </Badge>
    );
}
