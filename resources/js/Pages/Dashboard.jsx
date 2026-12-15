import { usePage } from '@inertiajs/react';
import { format, addDays, startOfWeek, isSameDay } from 'date-fns';
import {
    BedDouble,
    CalendarDays,
    Calendar as CalendarIcon,
    FileText,
    MoreHorizontal,
    PhoneCall,
    Plus,
    Scissors,
    Users,
} from 'lucide-react';
import {
    Area,
    AreaChart,
    CartesianGrid,
    Line,
    LineChart,
    ResponsiveContainer,
    Tooltip,
    XAxis,
    YAxis,
} from 'recharts';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { StatCard } from '@/src/components/data-display/stat-card';
import { formatCurrency } from '@/src/lib/formatters';
import { cn } from '@/src/lib/utils';

// Demo data — replace with Inertia props from the DashboardController
// as modules land (appointments, billing, wards).
const PATIENT_STATS = [
    { month: 'JAN', total: 900, inpatients: 1400 }, { month: 'FEB', total: 1200, inpatients: 1600 },
    { month: 'MAR', total: 1000, inpatients: 1500 }, { month: 'APR', total: 1500, inpatients: 2000 },
    { month: 'MAY', total: 900, inpatients: 1700 }, { month: 'JUN', total: 800, inpatients: 1400 },
    { month: 'JUL', total: 1856, inpatients: 1900 }, { month: 'Aug', total: 1600, inpatients: 1500 },
    { month: 'Sep', total: 1700, inpatients: 900 }, { month: 'Oct', total: 2100, inpatients: 800 },
    { month: 'Nov', total: 2200, inpatients: 1000 }, { month: 'Dec', total: 2600, inpatients: 1200 },
];

const SCHEDULE = [
    { time: '09:00' },
    { time: '10:00', title: 'Dentist meetup', range: '10:00pm - 11:00pm', tone: 'teal' },
    { time: '11:00' },
    { time: '12:00', title: 'Procedures', range: '12:00pm - 04:00pm', tone: 'gray' },
    { time: '01:00' },
];

const REPORTS = [
    { id: 1, text: 'A shower broken in room 123...', time: '1 minute ago' },
    { id: 2, text: 'A shower broken in room 123...', time: '1 minute ago' },
];

const INCOME_SPARK = [4, 6, 5, 8, 7, 9, 8, 10, 9, 12].map((v, i) => ({ i, v }));
const EXPENSE_SPARK = [8, 6, 7, 5, 6, 4, 6, 5, 3, 5].map((v, i) => ({ i, v }));

export default function Dashboard() {
    const { auth } = usePage().props;
    const firstName = auth?.user?.name?.split(' ')[0] ?? 'there';
    const today = new Date();
    const weekStart = startOfWeek(today, { weekStartsOn: 1 });
    const week = Array.from({ length: 7 }, (_, i) => addDays(weekStart, i));

    return (
        <AppLayout>
            {/* Greeting + date */}
            <div className="mb-6 flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight">
                        Hello, {firstName} 👋
                    </h1>
                    <p className="text-sm text-muted-foreground">
                        Here is the latest update for the last 7 days, check now
                    </p>
                </div>
                <div className="flex items-center gap-2 rounded-full border bg-white px-4 py-2 text-sm font-medium text-gray-600 shadow-sm">
                    <CalendarIcon className="h-4 w-4 text-muted-foreground" />
                    {format(today, 'EEEE, do MMMM')}
                </div>
            </div>

            {/* Stat cards */}
            <div className="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <StatCard variant="dark" title="Appointments" value="1,250" icon={CalendarDays} trend={4.8} />
                <StatCard title="Call consultancy" value="1,002" icon={PhoneCall} iconClass="bg-red-50 text-red-500" trend={40} trendLabel="from last week" />
                <StatCard title="Surgeries" value="60" icon={Scissors} iconClass="bg-cyan-50 text-cyan-600" trend={-25} />
                <StatCard title="Total patient" value="1,835" icon={Users} iconClass="bg-teal-50 text-teal-600" trend={21} />
            </div>

            {/* Chart + Today schedule */}
            <div className="mb-6 grid gap-4 xl:grid-cols-3">
                <div className="rounded-2xl bg-white p-5 shadow-sm dark:bg-card xl:col-span-2">
                    <div className="mb-4 flex items-center justify-between">
                        <h2 className="font-semibold">Patient statistics</h2>
                        <div className="flex gap-1 rounded-full bg-gray-100 p-1 text-xs font-medium">
                            {['Week', 'Month'].map((t) => (
                                <button key={t} className="rounded-full px-3 py-1 text-muted-foreground hover:text-foreground">
                                    {t}
                                </button>
                            ))}
                            <button className="rounded-full bg-white px-3 py-1 shadow-sm">
                                Year-{format(today, 'yyyy')}
                            </button>
                        </div>
                    </div>
                    <ResponsiveContainer width="100%" height={260}>
                        <AreaChart data={PATIENT_STATS} margin={{ left: -18, right: 8 }}>
                            <defs>
                                <linearGradient id="gTotal" x1="0" y1="0" x2="0" y2="1">
                                    <stop offset="0%" stopColor="#1f2937" stopOpacity={0.15} />
                                    <stop offset="100%" stopColor="#1f2937" stopOpacity={0} />
                                </linearGradient>
                                <linearGradient id="gIn" x1="0" y1="0" x2="0" y2="1">
                                    <stop offset="0%" stopColor="#17a085" stopOpacity={0.25} />
                                    <stop offset="100%" stopColor="#17a085" stopOpacity={0} />
                                </linearGradient>
                            </defs>
                            <CartesianGrid strokeDasharray="3 3" stroke="#f0f0f0" vertical={false} />
                            <XAxis dataKey="month" tick={{ fontSize: 11, fill: '#9ca3af' }} axisLine={false} tickLine={false} />
                            <YAxis tick={{ fontSize: 11, fill: '#9ca3af' }} axisLine={false} tickLine={false} />
                            <Tooltip />
                            <Area type="monotone" dataKey="total" name="Total patients" stroke="#1f2937" strokeWidth={2} fill="url(#gTotal)" />
                            <Area type="monotone" dataKey="inpatients" name="Inpatients" stroke="#17a085" strokeWidth={2} fill="url(#gIn)" />
                        </AreaChart>
                    </ResponsiveContainer>
                    <div className="mt-2 flex justify-center gap-6 text-xs text-muted-foreground">
                        <span className="flex items-center gap-2"><i className="h-2.5 w-2.5 rounded-full bg-gray-800" /> Total patients</span>
                        <span className="flex items-center gap-2"><i className="h-2.5 w-2.5 rounded-full bg-[#17a085]" /> Inpatients</span>
                    </div>
                </div>

                {/* Today / schedule */}
                <div className="rounded-2xl bg-white p-5 shadow-sm dark:bg-card">
                    <div className="mb-3 flex items-center justify-between">
                        <h2 className="font-semibold">
                            <span className="text-muted-foreground">Today</span>{' '}
                            {format(today, 'do MMM yyyy')}
                        </h2>
                        <button className="flex h-6 w-6 items-center justify-center rounded-full bg-[#0d6b58] text-white">
                            <Plus className="h-3.5 w-3.5" />
                        </button>
                    </div>
                    <div className="mb-4 grid grid-cols-7 gap-1 text-center">
                        {week.map((d) => (
                            <div
                                key={d.toISOString()}
                                className={cn(
                                    'rounded-lg py-1.5',
                                    isSameDay(d, today) && 'bg-[#0d5c4d] text-white'
                                )}
                            >
                                <p className="text-sm font-semibold">{format(d, 'd')}</p>
                                <p className="text-[10px] uppercase opacity-70">{format(d, 'EEE')}</p>
                            </div>
                        ))}
                    </div>
                    <div className="space-y-3">
                        {SCHEDULE.map((slot) => (
                            <div key={slot.time} className="flex items-start gap-3">
                                <span className="w-10 pt-1 text-xs text-muted-foreground">{slot.time}</span>
                                {slot.title && (
                                    <div
                                        className={cn(
                                            'flex flex-1 items-center justify-between rounded-xl border-l-4 p-3',
                                            slot.tone === 'teal'
                                                ? 'border-[#17a085] bg-[#e6f6f2]'
                                                : 'border-gray-300 bg-gray-50'
                                        )}
                                    >
                                        <div>
                                            <p className="text-sm font-semibold">{slot.title}</p>
                                            <p className="text-xs text-muted-foreground">{slot.range}</p>
                                        </div>
                                        <MoreHorizontal className="h-4 w-4 text-muted-foreground" />
                                    </div>
                                )}
                            </div>
                        ))}
                    </div>
                </div>
            </div>

            {/* Bottom row */}
            <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                {/* Balance */}
                <div className="rounded-2xl bg-white p-5 shadow-sm dark:bg-card">
                    <div className="mb-3 flex items-center justify-between">
                        <h2 className="font-semibold">Balance</h2>
                        <button className="text-xs text-muted-foreground">Open ⤢</button>
                    </div>
                    <div className="flex items-center gap-4">
                        <CircleProgress value={87} />
                        <div className="space-y-3">
                            <MoneyLine label="Total income" amount={8135450} spark={INCOME_SPARK} color="#17a085" />
                            <MoneyLine label="Total expense" amount={7999000} spark={EXPENSE_SPARK} color="#ef4444" />
                        </div>
                    </div>
                    <p className="mt-3 text-xs text-muted-foreground">Total Transaction Revenue</p>
                    <p className="text-lg font-bold">{formatCurrency(136450)}</p>
                </div>

                {/* Room occupancy */}
                <div className="rounded-2xl bg-white p-5 shadow-sm dark:bg-card">
                    <div className="mb-3 flex items-center justify-between">
                        <h2 className="font-semibold">Room occupancy</h2>
                        <MoreHorizontal className="h-4 w-4 text-muted-foreground" />
                    </div>
                    <div className="mb-4 flex items-baseline gap-2">
                        <p className="text-3xl font-bold">52</p>
                        <span className="text-sm font-medium text-emerald-600">+124</span>
                    </div>
                    <div className="space-y-3">
                        {[
                            { label: 'General room', count: 124 },
                            { label: 'Private room', count: 52 },
                        ].map((room) => (
                            <div key={room.label} className="flex items-center justify-between rounded-xl border p-3">
                                <span className="flex items-center gap-3 text-sm font-medium">
                                    <span className="flex h-8 w-8 items-center justify-center rounded-lg bg-[#e6f6f2] text-[#0d6b58]">
                                        <BedDouble className="h-4 w-4" />
                                    </span>
                                    {room.label}
                                </span>
                                <span className="font-semibold">{room.count}</span>
                            </div>
                        ))}
                    </div>
                </div>

                {/* Reports */}
                <div className="rounded-2xl bg-white p-5 shadow-sm dark:bg-card">
                    <div className="mb-3 flex items-center justify-between">
                        <h2 className="font-semibold">Reports</h2>
                        <MoreHorizontal className="h-4 w-4 text-muted-foreground" />
                    </div>
                    <div className="space-y-3">
                        {REPORTS.map((r) => (
                            <div key={r.id} className="flex items-center gap-3 rounded-xl border p-3">
                                <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-[#e6f6f2] text-[#0d6b58]">
                                    <FileText className="h-4 w-4" />
                                </span>
                                <div className="min-w-0 flex-1">
                                    <p className="truncate text-sm font-medium">{r.text}</p>
                                    <p className="text-xs text-muted-foreground">{r.time}</p>
                                </div>
                                <button className="shrink-0 text-xs font-medium text-muted-foreground hover:text-foreground">
                                    View report →
                                </button>
                            </div>
                        ))}
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}

function CircleProgress({ value }) {
    const r = 42;
    const c = 2 * Math.PI * r;
    return (
        <div className="relative h-28 w-28 shrink-0">
            <svg viewBox="0 0 100 100" className="h-full w-full -rotate-90">
                <circle cx="50" cy="50" r={r} fill="none" stroke="#e8f4f0" strokeWidth="12" />
                <circle
                    cx="50" cy="50" r={r} fill="none" stroke="#17a085" strokeWidth="12"
                    strokeLinecap="round" strokeDasharray={c}
                    strokeDashoffset={c * (1 - value / 100)}
                />
            </svg>
            <span className="absolute inset-0 flex items-center justify-center text-sm font-bold text-[#0d5c4d]">
                {value}%
            </span>
        </div>
    );
}

function MoneyLine({ label, amount, spark, color }) {
    return (
        <div>
            <p className="text-sm font-bold">{formatCurrency(amount)}</p>
            <div className="flex items-center gap-2">
                <p className="text-xs text-muted-foreground">{label}</p>
                <div className="h-6 w-16">
                    <ResponsiveContainer width="100%" height="100%">
                        <LineChart data={spark}>
                            <Line type="monotone" dataKey="v" stroke={color} strokeWidth={1.5} dot={false} />
                        </LineChart>
                    </ResponsiveContainer>
                </div>
            </div>
        </div>
    );
}
