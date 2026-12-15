/**
 * Permission helpers — read roles/permissions from the shared auth prop.
 * Usage: can(user, 'patients.create'), hasRole(user, 'doctor')
 */
export function can(user, permission) {
    if (!user) return false;
    const permissions = user.permissions || [];
    if (permissions.includes('*')) return true;
    return permissions.includes(permission);
}

export function canAny(user, permissions = []) {
    return permissions.some((p) => can(user, p));
}

export function hasRole(user, role) {
    if (!user) return false;
    const roles = user.roles || [];
    return Array.isArray(role) ? role.some((r) => roles.includes(r)) : roles.includes(role);
}
