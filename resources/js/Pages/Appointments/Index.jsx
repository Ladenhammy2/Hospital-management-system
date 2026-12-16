import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import {
    Ban,
    CalendarDays,
    CalendarPlus,
    CheckCircle2,
    ClipboardList,
    Clock,
    LogIn,
    MessageSquare,
    Play,
    RefreshCw,
    UserX,
    Footprints,
} from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { DataTable } from '@/src/components/data-display/data-table';
import { AppointmentStatusBadge } from '@/src/components/scheduling';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/src/components/ui/dialogs';
import { FormField } from '@/src/components/ui/forms';
import { Input, Textarea } from '@/src/components/ui/inputs';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/src/components/ui/tooltips';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatCurrency, formatDate } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

const selectClass =
    'flex h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-sm transition-colors focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-50';

function ActionButton({ label, onClick, href, destructive, children }) {
    const cls = cn(
        'inline-flex h-8 w-8 items-center justify-center rounded-md border border-input bg-white text-muted-foreground shadow-sm transition-colors hover:bg-gray-50 hover:text-foreground',
        destructive && 'text-destructive hover:bg-destructive/10'
    );
    const control = href ? (
        <Link href={href} className={cls} aria-label={label}>{children}</Link>
    ) : (
        <button type="button" onClick={onClick} className={cls} aria-label={label}>{children}</button>
    );

    return (
        <Tooltip delayDuration={0}>
            <TooltipTrigger asChild>{control}</TooltipTrigger>
            <TooltipContent>{label}</TooltipContent>
        </Tooltip>
    );
}

/** B2.3 — the day's appointments for this facility: filter by date,
 *  doctor, status; act per lifecycle (check-in → consult → complete,
 *  reschedule, cancel, no-show). Other B2.x surfaces open from the
 *  header actions. */
export default function Index({ rows, filters, doctorOptions, statusOptions }) {
    const { can } = usePermissions();
    const [rescheduling, setRescheduling] = useState(null);
    const [cancelling, setCancelling] = useState(null);
    const [reschedDate, setReschedDate] = useState('');
    const [reschedSlot, setReschedSlot] = useState('');
    const [slots, setSlots] = useState(null);
    const [slotsLoading, setSlotsLoading] = useState(false);
    const [cancelReason, setCancelReason] = useState('');

    const today = new Date().toISOString().slice(0, 10);

    const applyFilters = (patch) => {
        const next = { date: filters.date, status: filters.status || undefined, doctor_profile_id: filters.doctor_profile_id || undefined, ...patch };
        router.get(url('appointments'), next, { preserveState: true });
    };

    const loadSlots = async (doctorId, date, excludeId) => {
        setSlots(null);
        setReschedSlot('');
        if (!doctorId || !date) return;
        setSlotsLoading(true);
        try {
            const res = await fetch(url(`appointments/slots?doctor_profile_id=${doctorId}&date=${date}&exclude=${excludeId ?? ''}`));
            const json = await res.json();
            setSlots(json.slots ?? []);
        } finally {
            setSlotsLoading(false);
        }
    };

    const openReschedule = (a) => {
        setRescheduling(a);
        setReschedDate(a.date);
        setReschedSlot('');
        loadSlots(a.doctor_profile_id, a.date, a.id);
    };

    const act = (a, action, data = {}) =>
        router.patch(url(`appointments/${a.id}/${action}`), data, { preserveScroll: true });

    const submitReschedule = () =>
        router.patch(
            url(`appointments/${rescheduling.id}/reschedule`),
            { date: reschedDate, start_time: reschedSlot },
            {
                preserveScroll: true,
                onSuccess: () => setRescheduling(null),
            }
        );

    const submitCancel = () =>
        router.patch(
            url(`appointments/${cancelling.id}/cancel`),
            { reason: cancelReason },
            {
                preserveScroll: true,
                onSuccess: () => { setCancelling(null); setCancelReason(''); },
            }
        );

    const columns = [
        { accessorKey: 'appointment_number', header: 'Number' },
        {
            accessorKey: 'start',
            header: 'Time',
            cell: ({ row }) => (
                <span className="whitespace-nowrap font-medium">
                    {row.original.start} – {row.original.end}
                </span>
            ),
        },
        {
            accessorKey: 'patient',
            header: 'Patient',
            cell: ({ row }) => {
                const p = row.original.patient;
                if (!p) return '—';
                return (
                    <div className="flex flex-col">
                        {can('B1.3.view') ? (
                            <Link href={url(`patients/${p.id}`)} className="font-medium text-teal-700 hover:underline">
                                {p.name}
                            </Link>
                        ) : (
                            <span className="font-medium">{p.name}</span>
                        )}
                        <span className="text-xs text-muted-foreground">{p.mrn}{p.sex ? ` · ${p.sex}` : ''}</span>
                    </div>
                );
            },
        },
        { accessorKey: 'doctor', header: 'Doctor' },
        {
            accessorKey: 'clinic',
            header: 'Place',
            cell: ({ row }) => (
                <span>{row.original.clinic}{row.original.room ? ` · ${row.original.room}` : ''}</span>
            ),
        },
        {
            accessorKey: 'source',
            header: 'Source',
            cell: ({ getValue }) => <Badge variant="outline">{getValue()}</Badge>,
        },
        {
            accessorKey: 'fee',
            header: 'Fee',
            cell: ({ getValue }) => (getValue() != null ? formatCurrency(getValue()) : '—'),
        },
        {
            accessorKey: 'status',
            header: 'Status',
            cell: ({ row }) => (
                <div className="flex items-center gap-1.5">
                    <AppointmentStatusBadge status={row.original.status} />
                    {row.original.reschedule_count > 0 && (
                        <Tooltip delayDuration={0}>
                            <TooltipTrigger asChild>
                                <span><RefreshCw className="h-3.5 w-3.5 text-muted-foreground" /></span>
                            </TooltipTrigger>
                            <TooltipContent>Rescheduled ×{row.original.reschedule_count}</TooltipContent>
                        </Tooltip>
                    )}
                </div>
            ),
        },
        {
            id: 'actions',
            header: 'Actions',
            cell: ({ row }) => {
                const a = row.original;
                const canEdit = can('B2.3.edit');
                return (
                    <div className="flex items-center gap-1">
                        {a.status === 'scheduled' && a.date <= today && canEdit && (
                            <ActionButton label="Check in" onClick={() => act(a, 'check-in')}>
                                <LogIn className="h-4 w-4" />
                            </ActionButton>
                        )}
                        {a.status === 'checked_in' && canEdit && (
                            <ActionButton label="Start consultation" onClick={() => act(a, 'start-consult')}>
                                <Play className="h-4 w-4" />
                            </ActionButton>
                        )}
                        {a.status === 'in_consultation' && canEdit && (
                            <ActionButton label="Mark completed" onClick={() => act(a, 'complete')}>
                                <CheckCircle2 className="h-4 w-4" />
                            </ActionButton>
                        )}
                        {['scheduled', 'no_show'].includes(a.status) && canEdit && (
                            <ActionButton label="Reschedule" onClick={() => openReschedule(a)}>
                                <CalendarPlus className="h-4 w-4" />
                            </ActionButton>
                        )}
                        {a.status === 'scheduled' && can('B2.6.edit') && (
                            <ActionButton label="Mark no-show" onClick={() => act(a, 'no-show')}>
                                <UserX className="h-4 w-4" />
                            </ActionButton>
                        )}
                        {['scheduled', 'checked_in'].includes(a.status) && can('B2.3.void') && (
                            <ActionButton label="Cancel" destructive onClick={() => setCancelling(a)}>
                                <Ban className="h-4 w-4" />
                            </ActionButton>
                        )}
                    </div>
                );
            },
        },
    ];

    return (
        <AppLayout
            title="Appointments"
            description={`${formatDate(filters.date)} — ${rows.length} appointment${rows.length === 1 ? '' : 's'} at this facility.`}
            breadcrumbs={[{ label: 'Appointments' }]}
            actions={
                <div className="flex items-center gap-2">
                    {can('B2.1.view') && (
                        <Button asChild size="sm">
                            <Link href={url('appointments/book')}><CalendarPlus className="h-4 w-4" /> Book</Link>
                        </Button>
                    )}
                    {can('B2.4.view') && (
                        <Button asChild size="sm" variant="outline">
                            <Link href={url('appointments/walk-in')}><Footprints className="h-4 w-4" /> Walk-in</Link>
                        </Button>
                    )}
                    {can('B2.2.view') && (
                        <Button asChild size="sm" variant="outline">
                            <Link href={url('appointments/calendar')}><CalendarDays className="h-4 w-4" /> Calendar</Link>
                        </Button>
                    )}
                    {can('B2.5.view') && (
                        <Button asChild size="sm" variant="outline">
                            <Link href={url('appointments/reminders')}><MessageSquare className="h-4 w-4" /> Reminders</Link>
                        </Button>
                    )}
                    {can('B2.6.view') && (
                        <Button asChild size="sm" variant="outline">
                            <Link href={url('appointments/no-shows')}><UserX className="h-4 w-4" /> No-shows</Link>
                        </Button>
                    )}
                </div>
            }
        >
            <div className="mb-3 flex flex-wrap items-end gap-3">
                <FormField label="Date">
                    <Input
                        type="date"
                        value={filters.date}
                        onChange={(e) => applyFilters({ date: e.target.value })}
                        className="w-44"
                    />
                </FormField>
                <FormField label="Doctor">
                    <select
                        className={cn(selectClass, 'w-56')}
                        value={filters.doctor_profile_id ?? ''}
                        onChange={(e) => applyFilters({ doctor_profile_id: e.target.value || undefined })}
                    >
                        <option value="">All doctors</option>
                        {doctorOptions.map((d) => (
                            <option key={d.id} value={d.id}>{d.name}</option>
                        ))}
                    </select>
                </FormField>
                <FormField label="Status">
                    <select
                        className={cn(selectClass, 'w-44')}
                        value={filters.status ?? ''}
                        onChange={(e) => applyFilters({ status: e.target.value || undefined })}
                    >
                        <option value="">All statuses</option>
                        {statusOptions.map((s) => (
                            <option key={s} value={s}>{s.replace(/_/g, ' ')}</option>
                        ))}
                    </select>
                </FormField>
            </div>

            <DataTable
                columns={columns}
                data={rows}
                searchPlaceholder="Search number, patient or doctor…"
            />

            {/* Reschedule — pick a new date, then a free slot. */}
            <Dialog open={Boolean(rescheduling)} onOpenChange={(open) => !open && setRescheduling(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Reschedule {rescheduling?.appointment_number}</DialogTitle>
                        <DialogDescription>
                            {rescheduling?.patient?.name} · {rescheduling?.doctor} — currently{' '}
                            {formatDate(rescheduling?.date)} {rescheduling?.start}.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-4">
                        <FormField label="New date" required>
                            <Input
                                type="date"
                                min={today}
                                value={reschedDate}
                                onChange={(e) => {
                                    setReschedDate(e.target.value);
                                    loadSlots(rescheduling.doctor_profile_id, e.target.value, rescheduling.id);
                                }}
                            />
                        </FormField>
                        <FormField label="Available slots" required>
                            {slotsLoading ? (
                                <div className="flex items-center gap-2 text-sm text-muted-foreground"><Clock className="h-4 w-4 animate-spin" /> Loading…</div>
                            ) : slots && slots.length === 0 ? (
                                <p className="text-sm text-muted-foreground">No sessions on this date for this doctor.</p>
                            ) : (
                                <div className="grid max-h-56 grid-cols-3 gap-2 overflow-y-auto sm:grid-cols-4">
                                    {(slots ?? []).map((s) => (
                                        <button
                                            key={s.start}
                                            type="button"
                                            disabled={!s.available}
                                            onClick={() => setReschedSlot(s.start)}
                                            className={cn(
                                                'rounded-md border px-2 py-1.5 text-sm',
                                                reschedSlot === s.start
                                                    ? 'border-teal-600 bg-teal-600 text-white'
                                                    : s.available
                                                        ? 'border-input bg-white hover:bg-accent'
                                                        : 'cursor-not-allowed border-input bg-muted text-muted-foreground line-through'
                                            )}
                                        >
                                            {s.start}
                                        </button>
                                    ))}
                                </div>
                            )}
                        </FormField>
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setRescheduling(null)}>Close</Button>
                        <Button disabled={!reschedSlot} onClick={submitReschedule}>Reschedule</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Cancel — reason is required (U-2). */}
            <Dialog open={Boolean(cancelling)} onOpenChange={(open) => !open && setCancelling(null)}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Cancel {cancelling?.appointment_number}?</DialogTitle>
                        <DialogDescription>
                            {cancelling?.patient?.name} · {formatDate(cancelling?.date)} {cancelling?.start} — the slot
                            is released for rebooking. The record stays in history.
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Cancellation reason" required>
                        <Textarea
                            value={cancelReason}
                            onChange={(e) => setCancelReason(e.target.value)}
                            placeholder="e.g. Patient called to cancel"
                            rows={3}
                        />
                    </FormField>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setCancelling(null)}>Close</Button>
                        <Button variant="destructive" disabled={!cancelReason.trim()} onClick={submitCancel}>
                            Cancel appointment
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
