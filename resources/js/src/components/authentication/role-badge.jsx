import { Badge } from '@/src/components/ui/badges';

const ROLE_VARIANTS = {
    admin: 'destructive',
    doctor: 'default',
    nurse: 'info',
    receptionist: 'secondary',
    lab_technician: 'outline',
    pharmacist: 'outline',
    accountant: 'warning',
    radiologist: 'outline',
};

export function RoleBadge({ role }) {
    return (
        <Badge variant={ROLE_VARIANTS[role] || 'secondary'}>
            {(role || '').replace(/_/g, ' ')}
        </Badge>
    );
}
