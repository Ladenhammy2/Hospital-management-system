import { usePage } from '@inertiajs/react';
import { can, canAny, hasRole } from '@/src/lib/permissions';

/**
 * Permission checks bound to the authenticated user from
 * Inertia shared props. Use <PermissionGate> for JSX gating.
 */
export function usePermissions() {
    const { auth } = usePage().props;
    const user = auth?.user;

    return {
        user,
        can: (permission) => can(user, permission),
        canAny: (permissions) => canAny(user, permissions),
        hasRole: (role) => hasRole(user, role),
    };
}
