import { Badge } from '@/src/components/ui/badges';

const STATUS_VARIANTS = {
    queued: 'secondary',
    sent: 'info',
    delivered: 'success',
    failed: 'destructive',
};

/** SMS/notification delivery status. */
export function SmsStatusBadge({ status }) {
    return <Badge variant={STATUS_VARIANTS[status] || 'secondary'}>{status}</Badge>;
}
