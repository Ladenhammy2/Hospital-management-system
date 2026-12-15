import { Toaster } from 'sonner';

/**
 * Mounts the shared toast stack (sonner). Pages trigger toasts
 * through use-notifications — never call sonner directly.
 */
export function NotificationProvider({ children }) {
    return (
        <>
            {children}
            <Toaster position="top-right" richColors closeButton />
        </>
    );
}
