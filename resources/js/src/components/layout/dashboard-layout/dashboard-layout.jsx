import AppLayout from '@/src/components/layout/app-layout/app-layout';

/**
 * Dashboard layout — AppLayout with a stat-card grid region.
 * Pass stat cards via `stats`, page content as children.
 */
export default function DashboardLayout({ title = 'Dashboard', stats, actions, children }) {
    return (
        <AppLayout title={title} actions={actions}>
            {stats && <div className="mb-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">{stats}</div>}
            {children}
        </AppLayout>
    );
}
