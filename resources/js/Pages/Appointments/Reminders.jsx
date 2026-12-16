import { Link, router } from '@inertiajs/react';
import { ArrowLeft, MessageSquare, Send } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { Alert } from '@/src/components/ui/feedback';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDate, formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const STATUS_VARIANTS = {
    pending: 'secondary',
    sent: 'success',
    failed: 'destructive',
    skipped: 'outline',
};

/** B2.5 — SMS reminder queue: generated ahead of each appointment.
 *  Rows stay pending until an SMS provider gateway is integrated —
 *  nothing is marked sent that wasn't actually sent. */
export default function Reminders({ rows, counts }) {
    const { can } = usePermissions();

    const generate = () =>
        router.post(url('appointments/reminders/generate'), {}, { preserveScroll: true });

    const columns = [
        { accessorKey: 'appointment_number', header: 'Appointment' },
        { accessorKey: 'patient', header: 'Patient' },
        { accessorKey: 'doctor', header: 'Doctor' },
        {
            accessorKey: 'date',
            header: 'Appt date',
            cell: ({ row }) => `${formatDate(row.original.date)} ${row.original.start ?? ''}`,
        },
        { accessorKey: 'phone', header: 'Phone', cell: ({ getValue }) => getValue() ?? <span className="text-muted-foreground">—</span> },
        {
            accessorKey: 'channel',
            header: 'Channel',
            cell: ({ getValue }) => <Badge variant="outline">{getValue()}</Badge>,
        },
        {
            accessorKey: 'status',
            header: 'Status',
            cell: ({ getValue }) => <Badge variant={STATUS_VARIANTS[getValue()] || 'secondary'}>{getValue()}</Badge>,
        },
        {
            accessorKey: 'scheduled_for',
            header: 'Scheduled for',
            cell: ({ getValue }) => formatDateTime(getValue()),
        },
    ];

    return (
        <AppLayout
            title="Appointment reminders"
            description="SMS reminders queued ahead of each appointment — one per appointment per send time."
            breadcrumbs={[{ label: 'Appointments', href: url('appointments') }, { label: 'Reminders' }]}
            actions={
                <div className="flex items-center gap-2">
                    {can('B2.5.create') && (
                        <Button size="sm" onClick={generate}>
                            <Send className="h-4 w-4" /> Queue tomorrow's reminders
                        </Button>
                    )}
                    <Button asChild size="sm" variant="outline">
                        <Link href={url('appointments')}><ArrowLeft className="h-4 w-4" /> Back to list</Link>
                    </Button>
                </div>
            }
        >
            <Alert className="mb-4">
                No SMS gateway is configured yet — reminders queue as <b>pending</b> and will send once a
                provider is integrated. Pending rows are real queued work, not test data.
            </Alert>

            <div className="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-3">
                <StatCard title="Pending" value={counts.pending} icon={MessageSquare} />
                <StatCard title="Sent" value={counts.sent} icon={Send} />
                <StatCard title="Failed" value={counts.failed} icon={MessageSquare} />
            </div>

            <DataTable
                columns={columns}
                data={rows}
                searchPlaceholder="Search appointment, patient or phone…"
            />
        </AppLayout>
    );
}
