import { usePage } from '@inertiajs/react';
import { useEffect } from 'react';
import { toast } from 'sonner';

/**
 * Notifications API (sonner-backed). ALL transient messages surface as
 * toasts, top-right — never render an inline banner. Backend flashes
 * (flash.success/error/warning) and every shared validation error
 * (page.props.errors values) are bridged here automatically.
 */
export function useNotifications() {
    const { flash, errors } = usePage().props;

    useEffect(() => {
        if (flash?.success) toast.success(flash.success);
        if (flash?.error) toast.error(flash.error);
        if (flash?.warning) toast.warning(flash.warning);
    }, [flash]);

    useEffect(() => {
        Object.values(errors ?? {}).flat().filter(Boolean)
            .forEach((m) => toast.error(String(m), { id: `err:${m}` }));
    }, [errors]);

    return {
        success: (message) => toast.success(message),
        error: (message) => toast.error(message),
        info: (message) => toast.info(message),
        warning: (message) => toast.warning(message),
        promise: toast.promise,
    };
}
