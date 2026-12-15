import '../css/app.css';
import './src/styles/tokens.css';
import './src/styles/themes.css';
import './src/styles/globals.css';

import { createInertiaApp, router } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createRoot } from 'react-dom/client';
import { NotificationProvider } from '@/src/providers/notification-provider';
import { QueryProvider } from '@/src/providers/query-provider';
import { ThemeProvider } from '@/src/providers/theme-provider';
import { syncSharedSettings } from '@/src/lib/constants';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

// Keep formatters' SETTINGS in step with the shared `settings` prop.
router.on('navigate', (event) => syncSharedSettings(event.detail.page?.props?.settings));

createInertiaApp({
    title: (title) => `${title} - ${appName}`,
    resolve: (name) =>
        resolvePageComponent(
            `./Pages/${name}.jsx`,
            import.meta.glob('./Pages/**/*.jsx'),
        ),
    setup({ el, App, props }) {
        // First load: shared props come from the embedded page payload.
        try {
            syncSharedSettings(JSON.parse(el.dataset.page)?.props?.settings);
        } catch {
            /* fall back to env defaults */
        }

        const root = createRoot(el);

        root.render(
            <ThemeProvider>
                <QueryProvider>
                    <NotificationProvider>
                        <App {...props} />
                    </NotificationProvider>
                </QueryProvider>
            </ThemeProvider>
        );
    },
    progress: {
        color: '#0284c7',
    },
});
