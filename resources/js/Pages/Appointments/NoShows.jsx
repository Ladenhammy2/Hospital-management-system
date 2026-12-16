import { Link } from '@inertiajs/react';
import { ArrowLeft, CalendarX, Percent, UserX } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { formatDate, formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

/** B2.6 — no-show tracking: who missed, how often, and the running
 *  rate for this month. Marking happens from the appointment list
 *  (B2.6,edit on the transition). */
export default function NoShows({ rows, stats }) {
    const columns = [
        { accessorKey: 'appointment_number', header: 'Appointment' },
        {
            accessorKey: 'patient',
            header: 'Patient',
            cell: ({ row }) => (
                <div className="flex flex-col">
                    <span className="font-medium">{row.original.patient}</span>
                    <span className="text-xs text-muted-foreground">{row.original.mrn}</span>
                </div>
            ),
        },
        { accessorKey: 'phone', header: 'Phone', cell: ({ getValue }) => getValue() ?? <span className="text-muted-foreground">—</span> },
        { accessorKey: 'doctor', header: 'Doctor' },
        { accessorKey: 'clinic', header: 'Clinic' },
        {
            accessorKey: 'date',
            header: 'Appt date',
            cell: ({ row }) => `${formatDate(row.original.date)} ${row.original.start}`,
        },
        {
            accessorKey: 'no_show_at',
            header: 'Marked',
            cell: ({ getValue }) => formatDateTime(getValue()),
        },
        {
            accessorKey: 'reschedule_count',
            header: 'Rebooks',
            cell: ({ getValue }) => (getValue() > 0 ? <Badge variant="outline">×{getValue()}</Badge> : '—'),
        },
    ];

    return (
        <AppLayout
            title="No-show tracking"
            description="Appointments marked no-show — watch the rate and rebook repeat offenders deliberately."
            breadcrumbs={[{ label: 'Appointments', href: url('appointments') }, { label: 'No-shows' }]}
            actions={
                <Button asChild size="sm" variant="outline">
                    <Link href={url('appointments')}><ArrowLeft className="h-4 w-4" /> Back to list</Link>
                </Button>
            }
        >
            <div className="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-4">
                <StatCard title="No-shows (listed)" value={stats.total_no_shows} icon={UserX} />
                <StatCard title="This month" value={stats.this_month} icon={CalendarX} />
                <StatCard title="Booked this month" value={stats.booked_this_month} icon={CalendarX} />
                <StatCard title="No-show rate" value={`${stats.rate}%`} icon={Percent} />
            </div>

            <DataTable
                columns={columns}
                data={rows}
                searchPlaceholder="Search patient, MRN or doctor…"
            />
        </AppLayout>
    );
}
