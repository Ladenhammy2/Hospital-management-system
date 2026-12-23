import { useState } from 'react';
import { Link, router, useForm } from '@inertiajs/react';
import { Ban, Footprints, LogIn, Siren } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { PatientSearch } from '@/src/components/medical/patient';
import { VisitStatusBadge } from '@/src/components/scheduling';
import { AppointmentStatusBadge } from '@/src/components/scheduling';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/src/components/ui/dialogs';
import { FormField } from '@/src/components/ui/forms';
import { DateRangePicker, Textarea } from '@/src/components/ui/inputs';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/src/components/ui/tooltips';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDate } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';



const TYPE_VARIANTS = { appointment: 'secondary', walk_in: 'info', emergency: 'destructive' };


/** B3.1 — the check-in desk: today's expected bookings get queued
 *  with one action; walk-ins/emergencies register without a booking;
 *  arrivals list shows the live queue with triage tokens. */
export default function CheckIn({ expected, arrivals, doctorOptions, visitTypes, filters }) {
        const { can } = usePermissions();
    const [patient, setPatient] = useState(null);
    const [patientResults, setPatientResults] = useState([]);
    const [cancelling, setCancelling] = useState(null);

    // 'from' in over = an explicit picker change (clearing included
    // → back to today).
    const apply = (over = {}) => router.get(url('visits/check-in'), {
        from: 'from' in over ? (over.from || undefined) : (filters?.from || undefined),
        to: 'to' in over ? (over.to || undefined) : (filters?.to || undefined),
    }, { preserveState: true, preserveScroll: true });

    const isToday = (filters?.from ?? '') !== '' && filters.from === filters.to
        && filters.from === new Date().toISOString().slice(0, 10);
    const rangeLabel = filters?.from === filters?.to
        ? formatDate(filters?.from)
        : `${formatDate(filters?.from)} → ${formatDate(filters?.to)}`;

    const walkIn = useForm({
        patient_id: '', doctor_profile_id: '',
        visit_type: 'walk_in', check_in_notes: '',
    });
    const cancelForm = useForm({ reason: '' });

    const searchPatients = async (q) => {
        const res = await fetch(url(`visits/check-in/search?q=${encodeURIComponent(q)}`));
        const json = await res.json();
        setPatientResults(json.rows ?? []);
    };

    const checkIn = (a) =>
        router.post(url(`visits/check-in/appointment/${a.id}`), {}, { preserveScroll: true });

    const submitWalkIn = (e) => {
        e.preventDefault();
        walkIn.post(url('visits/check-in/walk-in'), {
            preserveScroll: true,
            onSuccess: () => { setPatient(null); setPatientResults([]); walkIn.reset(); },
        });
    };

    const submitCancel = () =>
        cancelForm.patch(url(`visits/${cancelling.id}/cancel`), {
            preserveScroll: true,
            onSuccess: () => { setCancelling(null); cancelForm.reset(); },
        });

    const expectedColumns = [
        {
            accessorKey: 'start',
            header: 'Time',
            cell: ({ row }) => (
                <span className="whitespace-nowrap font-medium">
                    {row.original.start} – {row.original.end}
                </span>
            ),
        },
        { accessorKey: 'appointment_number', header: 'Number' },
        {
            accessorKey: 'patient',
            header: 'Patient',
            cell: ({ row }) => {
                const p = row.original.patient;
                if (!p) return '—';
                return (
                    <div className="flex flex-col">
                        <span className="font-medium">{p.name}</span>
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
            accessorKey: 'status',
            header: 'Status',
            cell: ({ getValue }) => <AppointmentStatusBadge status={getValue()} />,
        },
        {
            id: 'actions',
            header: '',
            cell: ({ row }) => {
                const a = row.original;
                if (!can('B3.1.create')) return null;
                return (
                    <Tooltip delayDuration={0}>
                        <TooltipTrigger asChild>
                            <Button size="sm" onClick={() => checkIn(a)}>
                                <LogIn className="h-4 w-4" />
                                {a.status === 'checked_in' ? 'Queue visit' : 'Check in'}
                            </Button>
                        </TooltipTrigger>
                        <TooltipContent>Queue for triage — creates the visit</TooltipContent>
                    </Tooltip>
                );
            },
        },
    ];

    const arrivalColumns = [
        {
            accessorKey: 'token',
            header: 'Token',
            cell: ({ getValue }) =>
                getValue() ? <Badge variant="info" className="font-mono text-sm">{getValue()}</Badge> : '—',
        },
        { accessorKey: 'visit_number', header: 'Visit' },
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
                        <span className="text-xs text-muted-foreground">{p.mrn}</span>
                    </div>
                );
            },
        },
        {
            accessorKey: 'visit_type',
            header: 'Type',
            cell: ({ getValue }) => (
                <Badge variant={TYPE_VARIANTS[getValue()] ?? 'outline'}>
                    {String(getValue() ?? '').replace('_', ' ')}
                </Badge>
            ),
        },
        { accessorKey: 'doctor', header: 'Doctor', cell: ({ getValue }) => getValue() ?? '—' },
        { accessorKey: 'arrived', header: 'Arrived' },
        {
            accessorKey: 'status',
            header: 'Status',
            cell: ({ getValue }) => <VisitStatusBadge status={getValue()} />,
        },
        {
            accessorKey: 'notes',
            header: 'Notes',
            cell: ({ getValue }) => <span className="text-xs text-muted-foreground">{getValue() ?? ''}</span>,
        },
        {
            id: 'actions',
            header: '',
            cell: ({ row }) => {
                const v = row.original;
                if (v.status !== 'waiting_triage' || !can('B3.1.void')) return null;
                return (
                    <Tooltip delayDuration={0}>
                        <TooltipTrigger asChild>
                            <Button size="sm" variant="outline" onClick={() => setCancelling(v)}>
                                <Ban className="h-4 w-4" /> Cancel
                            </Button>
                        </TooltipTrigger>
                        <TooltipContent>Cancel arrival — booking is released</TooltipContent>
                    </Tooltip>
                );
            },
        },
    ];

    return (
        <AppLayout
            title="Check-in desk"
            description={`${rangeLabel} — ${expected.length} expected · ${arrivals.length} arrived at this facility.`}
            breadcrumbs={[{ label: 'Visits' }, { label: 'Check-in desk' }]}
        >

            <div className="mb-4 flex justify-end">
                <DateRangePicker className="w-72"
                    value={{ from: filters?.from ?? '', to: filters?.to ?? '' }}
                    onChange={(r) => apply({ from: r.from, to: r.to })} />
            </div>

            <div className="space-y-6">
                <Section title={`Expected ${isToday ? 'today' : 'in range'} — booked patients`}>
                    <DataTable
                        columns={expectedColumns}
                        data={expected}
                        searchPlaceholder="Search number, patient or doctor…"
                    />
                </Section>

                {can('B3.1.create') && (
                    <Section title="Walk-in / emergency check-in — no booking">
                        <form onSubmit={submitWalkIn} className="grid grid-cols-1 gap-4 lg:grid-cols-4">
                            <FormField label="Patient" required error={walkIn.errors.patient_id}
                                hint="Search by name, MRN or phone — this facility only."
                                className="lg:col-span-2">
                                <div className="space-y-2">
                                    <PatientSearch
                                        results={patientResults}
                                        onSearch={searchPatients}
                                        onSelect={(p) => {
                                            setPatient(p);
                                            walkIn.setData('patient_id', p.id);
                                        }}
                                    />
                                    {patient && (
                                        <div className="flex items-center gap-2 rounded-md border bg-muted/40 px-3 py-2 text-sm">
                                            <span className="font-medium">{patient.name}</span>
                                            <Badge variant="outline">{patient.mrn}</Badge>
                                            <span className="text-muted-foreground">{patient.phone}</span>
                                            <button
                                                type="button"
                                                className="ml-auto text-xs text-muted-foreground underline"
                                                onClick={() => { setPatient(null); walkIn.setData('patient_id', ''); }}
                                            >
                                                change
                                            </button>
                                        </div>
                                    )}
                                </div>
                            </FormField>
                            <FormField label="Type" required error={walkIn.errors.visit_type}>
                                <SearchableSelect
                                    value={walkIn.data.visit_type}
                                    onChange={(v) => walkIn.setData('visit_type', v)}
                                    options={visitTypes.map((t) => ({ value: t, label: t.replace('_', ' ') }))}
                                />
                            </FormField>
                            <FormField label="Doctor (optional)" error={walkIn.errors.doctor_profile_id}
                                hint="Leave empty — triage assigns.">
                                <SearchableSelect
                                    value={walkIn.data.doctor_profile_id}
                                    onChange={(v) => walkIn.setData('doctor_profile_id', v)}
                                    options={doctorOptions.map((d) => ({ value: d.id, label: d.name }))}
                                />
                            </FormField>
                            <FormField label="Notes" error={walkIn.errors.check_in_notes} className="lg:col-span-3">
                                <Textarea
                                    value={walkIn.data.check_in_notes}
                                    onChange={(e) => walkIn.setData('check_in_notes', e.target.value)}
                                    placeholder="Optional — e.g. presenting complaint"
                                    rows={2}
                                />
                            </FormField>
                            <div className="flex items-end">
                                <Button type="submit" disabled={walkIn.processing || !walkIn.data.patient_id}>
                                    {walkIn.data.visit_type === 'emergency'
                                        ? <Siren className="h-4 w-4" />
                                        : <Footprints className="h-4 w-4" />}
                                    Check in — joins triage
                                </Button>
                            </div>
                        </form>
                    </Section>
                )}

                <Section title={`${isToday ? "Today's" : 'In-range'} arrivals — visit queue`}>
                    <DataTable
                        columns={arrivalColumns}
                        data={arrivals}
                        searchPlaceholder="Search token, visit or patient…"
                    />
                </Section>
            </div>

            {/* Cancel arrival — reason required (U-2). */}
            <Dialog open={Boolean(cancelling)} onOpenChange={(open) => !open && setCancelling(null)}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Cancel {cancelling?.visit_number}?</DialogTitle>
                        <DialogDescription>
                            {cancelling?.patient?.name} — the visit and its queue token close, and a linked
                            booking is released to cancelled. The record stays in history.
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Cancellation reason" required error={cancelForm.errors.reason}>
                        <Textarea
                            value={cancelForm.data.reason}
                            onChange={(e) => cancelForm.setData('reason', e.target.value)}
                            placeholder="e.g. Checked in by mistake"
                            rows={3}
                        />
                    </FormField>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setCancelling(null)}>Close</Button>
                        <Button variant="destructive" disabled={!cancelForm.data.reason.trim() || cancelForm.processing}
                            onClick={submitCancel}>
                            Cancel visit
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
