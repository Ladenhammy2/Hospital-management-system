import { useSyncExternalStore } from 'react';

function subscribe(callback) {
    window.addEventListener('online', callback);
    window.addEventListener('offline', callback);
    return () => {
        window.removeEventListener('online', callback);
        window.removeEventListener('offline', callback);
    };
}

/** Online/offline status — warn users before losing form data on-prem. */
export function useNetworkStatus() {
    const isOnline = useSyncExternalStore(
        subscribe,
        () => navigator.onLine,
        () => true
    );
    return { isOnline };
}
