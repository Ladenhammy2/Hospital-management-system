import { Badge } from '@/src/components/ui/badges';

const STATUS_VARIANTS = {
    paid: 'success',
    partial: 'warning',
    pending: 'secondary',
    overdue: 'destructive',
    refunded: 'outline',
    cancelled: 'destructive',
};

export function PaymentStatusBadge({ status }) {
    return <Badge variant={STATUS_VARIANTS[status] || 'secondary'}>{status}</Badge>;
}
