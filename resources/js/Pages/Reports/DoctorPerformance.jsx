import { CalendarCheck, Clock, Stethoscope, Trophy, Users } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { EmptyState } from '@/src/components/ui/feedback';
import { ReportToolbar } from '@/src/components/reports';
import { formatDate, formatNumber } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const cell = (v) => <span className="text-xs">{v ?? '—'}</span>;
const num = (v) => <span className="text-xs">{formatNumber(v)}</span>;

/** B14.4 — Doctor performance: consultation volume, duration, wait,
 *  appointment reliability, and ordering intensity per clinician.
 *  Attribution is the encounter's doctor — the one who consulted, not
 *  the visit's triage assignment. */
export default function DoctorPerformance({ filters, report }) {
    const s = report.summary;

    const columns = [
        { accessorKey: 'doctor', header: 'Doctor', cell: ({ getValue }) => <span className="text-xs font-medium">{getValue()}</span> },
        { accessorKey: 'specialty', header: 'Specialty', cell: ({ getValue }) => cell(getValue()) },
        { accessorKey: 'consults', header: 'Consults', cell: ({ getValue }) => <span className="text-xs font-semibold">{formatNumber(getValue())}</span> },
        { accessorKey: 'outpatient', header: 'OPD', cell: ({ getValue }) => num(getValue()) },
        { accessorKey: 'inpatient', header: 'IPD', cell: ({ getValue }) => num(getValue()) },
        { accessorKey: 'emergency', header: 'EM', cell: ({ getValue }) => num(getValue()) },
        { accessorKey: 'patients', header: 'Patients', cell: ({ getValue }) => num(getValue()) },
        { accessorKey: 'new', header: 'New', cell: ({ getValue }) => num(getValue()) },
        { accessorKey: 'revisit', header: 'Revisit', cell: ({ getValue }) => num(getValue()) },
        { accessorKey: 'avg_consult_min', header: 'Consult min', cell: ({ getValue }) => cell(getValue() ?? '—') },
        { accessorKey: 'unsigned', header: 'Open', cell: ({ getValue }) => getValue() > 0
            ? <Badge variant="warning">{formatNumber(getValue())}</Badge> : num(getValue()) },
        { accessorKey: 'avg_wait_min', header: 'Wait min', cell: ({ getValue }) => cell(getValue() ?? '—') },
        { accessorKey: 'consults_per_day', header: 'Per day', cell: ({ getValue }) => num(getValue()) },
        { accessorKey: 'appts_booked', header: 'Appts', cell: ({ getValue }) => num(getValue()) },
        { accessorKey: 'appt_kept_pct', header: 'Kept %', cell: ({ getValue }) => cell(getValue() === null ? '—' : `${getValue()}%`) },
        { accessorKey: 'dx_coded_pct', header: 'Coded %', cell: ({ getValue }) => cell(getValue() === null ? '—' : `${getValue()}%`) },
        { accessorKey: 'dx_notifiable', header: 'Notifiable', cell: ({ getValue }) => getValue() > 0
            ? <Badge variant="warning">{formatNumber(getValue())}</Badge> : num(getValue()) },
        { accessorKey: 'lab_orders', header: 'Labs', cell: ({ getValue }) => num(getValue()) },
        { accessorKey: 'imaging_orders', header: 'Imaging', cell: ({ getValue }) => num(getValue()) },
        { accessorKey: 'procedure_orders', header: 'Procs', cell: ({ getValue }) => num(getValue()) },
        { accessorKey: 'rx_signed', header: 'Rx', cell: ({ getValue }) => num(getValue()) },
    ];

    const dayColumns = [
        { accessorKey: 'date', header: 'Date', cell: ({ getValue }) => <span className="text-xs">{formatDate(getValue())}</span> },
        { accessorKey: 'doctor', header: 'Doctor', cell: ({ getValue }) => cell(getValue()) },
        { accessorKey: 'consults', header: 'Consults', cell: ({ getValue }) => num(getValue()) },
    ];

    return (
        <AppLayout
            title="Doctor performance"
            description="B14.4 — per-clinician volume, consultation time, patient wait, appointment reliability, and ordering intensity."
            breadcrumbs={[{ label: 'Reports', href: url('reports') }, { label: 'Doctor performance' }]}
        >
            <ReportToolbar
                route="reports/doctor-performance"
                filters={filters}
                selects={[{ key: 'doctor_profile_id', label: 'Doctor', options: report.doctors, placeholder: 'All doctors' }]}
                export={{ cap: 'B14.4.export', url: 'reports/doctor-performance-export' }}
            />

            <div className="mb-4 grid grid-cols-2 gap-4 lg:grid-cols-5">
                <StatCard title="Doctors" value={formatNumber(s.doctors)} icon={Stethoscope} />
                <StatCard title="Consultations" value={formatNumber(s.consults)} icon={Users} />
                <StatCard title="Avg consult" value={s.avg_consult_min === null ? '—' : `${s.avg_consult_min} min`} icon={Clock} />
                <StatCard title="Appointments kept" value={s.kept_pct === null ? '—' : `${s.kept_pct}%`} icon={CalendarCheck} />
                <StatCard title="Busiest" value={s.busiest} icon={Trophy} />
            </div>

            <div className="mb-4">
                <Section
                    title="Per-doctor matrix"
                    description="Consults = encounters started in-window (the encounter's doctor, not the visit's assignment). Open = encounters never closed (ended_at still null). Kept % = completed ÷ (completed + no-show). Coded % = share of counted diagnoses carrying an ICD code."
                >
                    <DataTable columns={columns} data={report.rows} pageSize={15}
                        empty={<EmptyState icon={Stethoscope} title="No consultations" description="No encounters started in this window." />} />
                </Section>
            </div>

            <Section title="Per-day activity" description="Consultation count per doctor per day — the utilization trend.">
                <DataTable columns={dayColumns} data={report.byDay} pageSize={15}
                    empty={<EmptyState icon={Stethoscope} title="No consultations" description="No encounters started in this window." />} />
            </Section>
        </AppLayout>
    );
}
