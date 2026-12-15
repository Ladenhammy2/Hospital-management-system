import { usePage } from '@inertiajs/react';
import { createContext, useContext } from 'react';
import { can, canAny, hasRole } from '@/src/lib/permissions';

const AuthContext = createContext({ user: null, tenant: {}, settings: {} });

/**
 * Exposes the authenticated user, tenant (company/branch) and system
 * settings shared by HandleInertiaRequests to the whole tree.
 */
export function AuthProvider({ children }) {
    const { auth, tenant, settings } = usePage().props;
    const user = auth?.user ?? null;

    const value = {
        user,
        company: tenant?.company ?? null,
        branch: tenant?.branch ?? null,
        settings: settings ?? {},
        can: (p) => can(user, p),
        canAny: (p) => canAny(user, p),
        hasRole: (r) => hasRole(user, r),
    };

    return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}

export const useAuth = () => useContext(AuthContext);
