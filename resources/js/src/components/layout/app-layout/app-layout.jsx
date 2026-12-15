import { Head } from '@inertiajs/react';
import { Navbar } from '@/src/components/layout/navbar';
import { PageHeader } from '@/src/components/layout/page-header';
import { Sidebar } from '@/src/components/layout/sidebar';
import { TooltipProvider } from '@/src/components/ui/tooltips';
import { useNotifications } from '@/src/hooks/use-notifications';
import { AuthProvider } from '@/src/providers/auth-provider';
import { useTheme } from '@/src/providers/theme-provider';

/**
 * THE shared application shell — every authenticated page must render
 * through AppLayout so navigation, header and flash toasts stay uniform.
 */
export default function AppLayout({ title, description, breadcrumbs, actions, children }) {
    useNotifications(); // surfaces Laravel flash messages as toasts
    useTheme();

    return (
        <AuthProvider>
            <TooltipProvider>
                <Head title={title} />
                <div className="flex h-screen bg-[#f3f5f8] dark:bg-background">
                <Sidebar />
                <div className="flex min-w-0 flex-1 flex-col">
                    <Navbar />
                    <main className="flex-1 overflow-y-auto p-6">
                        {(title || actions) && (
                            <PageHeader
                                title={title}
                                description={description}
                                breadcrumbs={breadcrumbs}
                                actions={actions}
                            />
                        )}
                        {children}
                    </main>
                </div>
                </div>
            </TooltipProvider>
        </AuthProvider>
    );
}
