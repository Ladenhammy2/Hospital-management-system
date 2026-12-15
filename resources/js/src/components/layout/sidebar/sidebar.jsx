import { useEffect, useState } from 'react';
import { Link, usePage } from '@inertiajs/react';
import {
    Activity,
    BarChart3,
    BookUser,
    Briefcase,
    CalendarDays,
    ChevronDown,
    Church,
    CreditCard,
    Database,
    Droplets,
    FileText,
    Flag,
    GraduationCap,
    HeartHandshake,
    HeartPulse,
    HelpCircle,
    Hospital,
    IdCard,
    KeyRound,
    Languages,
    LayoutDashboard,
    Link2,
    Megaphone,
    PanelLeftClose,
    PanelLeftOpen,
    PersonStanding,
    Settings,
    ShieldCheck,
    UserCog,
    Users,
    UsersRound,
} from 'lucide-react';
import { cn } from '@/src/lib/utils';
import { appBase } from '@/src/lib/url';
import { usePermissions } from '@/src/hooks/use-permissions';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/src/components/ui/tooltips';

const MAIN_MENU = [
    { label: 'Dashboard', href: 'dashboard', icon: LayoutDashboard },
    { label: 'Patients', href: 'patients', icon: Users, permission: 'B1.2.view' },
    { label: 'Appointments', href: 'appointments', icon: CalendarDays, permission: 'B2.3.view' },
    { label: 'Payments', href: 'payments', icon: CreditCard, permission: 'B9.3.view' },
    { label: 'Employees', href: 'employees', icon: UserCog, permission: 'A3.1.view' },
    { label: 'Activity', href: 'activity', icon: Activity },
];

const MASTER_MENU = [
    { label: 'Gender', href: 'masters/genders', icon: PersonStanding, permission: 'A4.1.view' },
    { label: 'Title', href: 'masters/titles', icon: BookUser, permission: 'A4.2.view' },
    { label: 'Marital Status', href: 'masters/marital-status', icon: HeartHandshake, permission: 'A4.3.view' },
    { label: 'Blood Group', href: 'masters/blood-groups', icon: Droplets, permission: 'A4.4.view' },
    { label: 'Religion', href: 'masters/religion', icon: Church, permission: 'A4.5.view' },
    { label: 'Occupation', href: 'masters/occupations', icon: Briefcase, permission: 'A4.6.view' },
    { label: 'Education Level', href: 'masters/education-levels', icon: GraduationCap, permission: 'A4.7.view' },
    { label: 'Nationality', href: 'masters/nationalities', icon: Flag, permission: 'A4.8.view' },
    { label: 'Ethnic Group / Tribe', href: 'masters/ethnic-groups', icon: UsersRound, permission: 'A4.9.view' },
    { label: 'Languages', href: 'masters/languages', icon: Languages, permission: 'A4.10.view' },
    { label: 'Relationship Types', href: 'masters/relationship-types', icon: Link2, permission: 'A4.12.view' },
    { label: 'ID Types', href: 'masters/id-types', icon: IdCard, permission: 'A4.13.view' },
    { label: 'Referral Sources', href: 'masters/referral-sources', icon: Megaphone, permission: 'A4.15.view' },
    { label: 'Referring Facilities / Doctors', href: 'masters/referring-facilities', icon: Hospital, permission: 'A4.16.view' },
];

const OTHER_MENU = [
    { label: 'Statistics', href: 'statistics', icon: BarChart3, permission: 'B14.11.view' },
    { label: 'Help & Center', href: 'help', icon: HelpCircle },
    { label: 'Users', href: 'users', icon: ShieldCheck, permission: 'A1.1.view' },
    { label: 'Roles', href: 'roles', icon: KeyRound, permission: 'A1.2.view' },
    { label: 'Settings', href: 'settings', icon: Settings, permission: 'A1.6.view' },
    { label: 'Login audit', href: 'login-audit', icon: Activity, permission: 'A1.5.view' },
    { label: 'Audit trail', href: 'audit-trail', icon: FileText, permission: 'A1.7.view' },
    { label: 'Reports', href: 'reports', icon: FileText, permission: 'B14.1.view' },
];

const STORAGE_KEY = 'clinic.sidebar.collapsed';

/** Shared sidebar — dark teal shell with permission-filtered nav sections. */
export function Sidebar({ className }) {
    const { url: currentUrl } = usePage();
    const { can } = usePermissions();
    const [collapsed, setCollapsed] = useState(
        () => localStorage.getItem(STORAGE_KEY) === '1'
    );
    const base = appBase();
    const currentPath = currentUrl.startsWith(base)
        ? currentUrl.slice(base.length)
        : currentUrl;

    useEffect(() => {
        localStorage.setItem(STORAGE_KEY, collapsed ? '1' : '0');
    }, [collapsed]);

    const visibleItems = (items) =>
        items.filter((item) => !item.permission || can(item.permission));

    const NavItem = ({ item }) => {
        const active = currentPath.startsWith(`/${item.href}`);
        const link = (
            <Link
                href={`${base}/${item.href}`}
                className={cn(
                    'flex items-center gap-3 rounded-xl text-sm font-medium transition-colors',
                    collapsed ? 'justify-center px-0 py-2.5' : 'px-3 py-2.5',
                    active
                        ? 'bg-[#17a085] text-white shadow-sm'
                        : 'text-white/70 hover:bg-white/10 hover:text-white'
                )}
            >
                <item.icon className="h-[18px] w-[18px] shrink-0" />
                {!collapsed && <span className="truncate">{item.label}</span>}
            </Link>
        );

        if (!collapsed) return <li key={item.href}>{link}</li>;

        return (
            <li key={item.href}>
                <Tooltip delayDuration={0}>
                    <TooltipTrigger asChild>{link}</TooltipTrigger>
                    <TooltipContent side="right">{item.label}</TooltipContent>
                </Tooltip>
            </li>
        );
    };

    const NavDropdown = ({ label, icon: Icon, items }) => {
        const visible = visibleItems(items);
        const active = currentPath.startsWith('/masters');
        const [open, setOpen] = useState(active);
        if (!visible.length) return null;

        if (collapsed) {
            return (
                <div>
                    <div className="mx-2 mb-2 border-t border-white/10" />
                    <ul className="space-y-1">
                        <li>
                            <Tooltip delayDuration={0}>
                                <TooltipTrigger asChild>
                                    <Link
                                        href={`${base}/${visible[0].href}`}
                                        className={cn(
                                            'flex items-center justify-center rounded-xl px-0 py-2.5 text-sm font-medium transition-colors',
                                            active
                                                ? 'bg-[#17a085] text-white shadow-sm'
                                                : 'text-white/70 hover:bg-white/10 hover:text-white'
                                        )}
                                    >
                                        <Icon className="h-[18px] w-[18px] shrink-0" />
                                    </Link>
                                </TooltipTrigger>
                                <TooltipContent side="right">{label}</TooltipContent>
                            </Tooltip>
                        </li>
                    </ul>
                </div>
            );
        }

        return (
            <div>
                <ul className="space-y-1">
                    <li>
                        <button
                            type="button"
                            onClick={() => setOpen((v) => !v)}
                            aria-expanded={open}
                            className={cn(
                                'flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-medium transition-colors',
                                active
                                    ? 'bg-white/10 text-white'
                                    : 'text-white/70 hover:bg-white/10 hover:text-white'
                            )}
                        >
                            <Icon className="h-[18px] w-[18px] shrink-0" />
                            <span className="min-w-0 flex-1 truncate text-left">{label}</span>
                            <ChevronDown
                                className={cn('h-4 w-4 shrink-0 transition-transform', open && 'rotate-180')}
                            />
                        </button>
                        {open && (
                            <ul className="mt-1 space-y-0.5">
                                {visible.map((item) => {
                                    const itemActive = currentPath.startsWith(`/${item.href}`);
                                    return (
                                        <li key={item.href}>
                                            <Link
                                                href={`${base}/${item.href}`}
                                                className={cn(
                                                    'flex items-center gap-2.5 truncate rounded-lg py-2 pl-9 pr-3 text-[13px] transition-colors',
                                                    itemActive
                                                        ? 'bg-[#17a085] font-medium text-white shadow-sm'
                                                        : 'text-white/60 hover:bg-white/10 hover:text-white'
                                                )}
                                            >
                                                {item.icon && (
                                                    <item.icon className="h-[15px] w-[15px] shrink-0" />
                                                )}
                                                <span className="truncate">{item.label}</span>
                                            </Link>
                                        </li>
                                    );
                                })}
                            </ul>
                        )}
                    </li>
                </ul>
            </div>
        );
    };

    const NavSection = ({ label, items }) => {
        const visible = visibleItems(items);
        if (!visible.length) return null;
        return (
            <div>
                {collapsed ? (
                    <div className="mx-2 mb-2 border-t border-white/10" />
                ) : (
                    <p className="mb-2 px-3 text-[10px] font-semibold uppercase tracking-[0.2em] text-white/40">
                        {label}
                    </p>
                )}
                <ul className="space-y-1">
                    {visible.map((item) => (
                        <NavItem key={item.href} item={item} />
                    ))}
                </ul>
            </div>
        );
    };

    return (
        <aside
            className={cn(
                'flex h-full flex-col bg-[#0d4f43] text-white rounded-tr-[1.75rem] transition-[width] duration-200',
                collapsed ? 'w-[4.5rem]' : 'w-60',
                className
            )}
        >
            <div
                className={cn(
                    'flex h-16 items-center gap-2.5 px-5',
                    collapsed && 'justify-center px-0'
                )}
            >
                <span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-[#17a085]">
                    <HeartPulse className="h-5 w-5 text-white" />
                </span>
                {!collapsed && (
                    <>
                        <span className="min-w-0 flex-1 truncate text-xl font-bold tracking-tight">
                            Clinic HMS
                        </span>
                        <button
                            type="button"
                            onClick={() => setCollapsed(true)}
                            className="rounded-lg p-1.5 text-white/60 transition-colors hover:bg-white/10 hover:text-white"
                            aria-label="Collapse sidebar"
                        >
                            <PanelLeftClose className="h-5 w-5" />
                        </button>
                    </>
                )}
            </div>

            <nav className="flex-1 space-y-6 overflow-y-auto px-3 py-4">
                <NavSection label="Menu" items={MAIN_MENU} />
                <NavDropdown label="Master" icon={Database} items={MASTER_MENU} />
                <NavSection label="Other Menu" items={OTHER_MENU} />
            </nav>

            {collapsed && (
                <div className="px-3 pb-4">
                    <button
                        type="button"
                        onClick={() => setCollapsed(false)}
                        className="flex w-full items-center justify-center rounded-xl py-2.5 text-white/60 transition-colors hover:bg-white/10 hover:text-white"
                        aria-label="Expand sidebar"
                    >
                        <PanelLeftOpen className="h-5 w-5" />
                    </button>
                </div>
            )}
        </aside>
    );
}
