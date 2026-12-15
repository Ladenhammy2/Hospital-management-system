import { usePermissions } from '@/src/hooks/use-permissions';

/**
 * Gate UI by permission or role — wrap actions/regions that should
 * only render for authorized roles. Falls back to `fallback`.
 */
export function PermissionGate({ permission, permissions, role, fallback = null, children }) {
    const { can, canAny, hasRole } = usePermissions();

    const allowed = permission
        ? can(permission)
        : permissions
          ? canAny(permissions)
          : role
            ? hasRole(role)
            : true;

    return allowed ? children : fallback;
}
