import '../css/app.css';
import './src/styles/tokens.css';
import './src/styles/themes.css';
import './src/styles/globals.css';

import { createInertiaApp } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createRoot } from 'react-dom/client';
import { NotificationProvider } from '@/src/providers/notification-provider';
import { QueryProvider } from '@/src/providers/query-provider';
import { ThemeProvider } from '@/src/providers/theme-provider';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

createInertiaApp({
    title: (title) => `${title} - ${appName}`,
    resolve: (name) =>
        resolvePageComponent(
            `./Pages/${name}.jsx`,
            import.meta.glob('./Pages/**/*.jsx'),
        ),
    setup({ el, App, props }) {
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
