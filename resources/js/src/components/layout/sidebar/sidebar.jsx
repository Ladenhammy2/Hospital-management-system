import { Link, usePage } from '@inertiajs/react';
import {
    Activity,
    BarChart3,
    CalendarDays,
    CreditCard,
    FileText,
    HeartPulse,
    HelpCircle,
    LayoutDashboard,
    Settings,
    UserCog,
    Users,
} from 'lucide-react';
import { cn } from '@/src/lib/utils';
import { appBase } from '@/src/lib/url';
import { usePermissions } from '@/src/hooks/use-permissions';

const MAIN_MENU = [
    { label: 'Dashboard', href: 'dashboard', icon: LayoutDashboard },
    { label: 'Patients', href: 'patients', icon: Users, permission: 'patients.view' },
    { label: 'Appointments', href: 'appointments', icon: CalendarDays, permission: 'appointments.view' },
    { label: 'Payments', href: 'payments', icon: CreditCard, permission: 'billing.view' },
    { label: 'Employees', href: 'employees', icon: UserCog, permission: 'users.view' },
    { label: 'Activity', href: 'activity', icon: Activity },
];

const OTHER_MENU = [
    { label: 'Statistics', href: 'statistics', icon: BarChart3, permission: 'reports.view' },
    { label: 'Help & Center', href: 'help', icon: HelpCircle },
    { label: 'Settings', href: 'settings', icon: Settings, permission: 'settings.view' },
    { label: 'Reports', href: 'reports', icon: FileText, permission: 'reports.view' },
];

/** Shared sidebar — dark teal shell with permission-filtered nav sections. */
export function Sidebar({ className }) {
    const { url: currentUrl } = usePage();
    const { can } = usePermissions();
    const base = appBase();
    const currentPath = currentUrl.startsWith(base)
        ? currentUrl.slice(base.length)
        : currentUrl;

    const visibleItems = (items) =>
        items.filter((item) => !item.permission || can(item.permission));

    const NavSection = ({ label, items }) => {
        const visible = visibleItems(items);
        if (!visible.length) return null;
        return (
            <div>
                <p className="mb-2 px-3 text-[10px] font-semibold uppercase tracking-[0.2em] text-white/40">
                    {label}
                </p>
                <ul className="space-y-1">
                    {visible.map((item) => {
                        const active = currentPath.startsWith(`/${item.href}`);
                        return (
                            <li key={item.href}>
                                <Link
                                    href={`${base}/${item.href}`}
                                    className={cn(
                                        'flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-medium transition-colors',
                                        active
                                            ? 'bg-[#17a085] text-white shadow-sm'
                                            : 'text-white/70 hover:bg-white/10 hover:text-white'
                                    )}
                                >
                                    <item.icon className="h-[18px] w-[18px]" />
                                    {item.label}
                                </Link>
                            </li>
                        );
                    })}
                </ul>
            </div>
        );
    };

    return (
        <aside
            className={cn(
                'flex h-full w-60 flex-col bg-[#0d4f43] text-white rounded-tr-[1.75rem]',
                className
            )}
        >
            <div className="flex h-16 items-center gap-2.5 px-5">
                <span className="flex h-8 w-8 items-center justify-center rounded-lg bg-[#17a085]">
                    <HeartPulse className="h-5 w-5 text-white" />
                </span>
                <span className="text-xl font-bold tracking-tight">Clinic HMS</span>
            </div>

            <nav className="flex-1 space-y-6 overflow-y-auto px-3 py-4">
                <NavSection label="Menu" items={MAIN_MENU} />
                <NavSection label="Other Menu" items={OTHER_MENU} />
            </nav>
        </aside>
    );
}
