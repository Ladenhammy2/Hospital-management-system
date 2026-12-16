import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { ArrowRight, History as HistoryIcon, Ticket } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { DataTable } from '@/src/components/data-display/data-table';
import { PatientSearch } from '@/src/components/medical/patient';
import { VisitStatusBadge } from '@/src/components/scheduling';
import { Badge } from '@/src/components/ui/badges';
import { FormField } from '@/src/components/ui/forms';
import { formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

const TYPE_VARIANTS = { appointment: 'secondary', walk_in: 'info', emergency: 'destructive' };

const TOKEN_TONES = {
    waiting: 'bg-slate-100 text-slate-600',
    called: 'bg-amber-100 text-amber-700',
    in_service: 'bg-emerald-100 text-emerald-700',
    done: 'bg-emerald-50 text-emerald-600',
    skipped: 'bg-slate-100 text-slate-400 line-through',
    no_answer: 'bg-rose-50 text-rose-600',
};

function Section({ title, children }) {
    return (
        <section className="rounded-lg border bg-white p-6 shadow-sm">
            <h2 className="mb-4 text-sm font-semibold">{title}</h2>
            {children}
        </section>
    );
}

function Stat({ label, value }) {
    return (
        <div className="rounded-md border bg-muted/30 px-4 py-2 text-center">
            <div className="text-lg font-semibold">{value}</div>
            <div className="text-[11px] uppercase tracking-wide text-muted-foreground">{label}</div>
        </div>
    );
}

/** B3.5 — the per-patient encounter ledger: pick a patient, see every
 *  visit this facility has had with them, newest first. Read-only —
 *  the ledger itself is the record. */
export default function History({ patient, visits, stats }) {
    const [results, setResults] = useState([]);

    const search = async (q) => {
        const res = await fetch(url(`visits/history/search?q=${encodeURIComponent(q)}`));
        const json = await res.json();
        setResults(json.rows ?? []);
    };

    const openPatient = (p) =>
        router.get(url('visits/history'), { patient: p.id }, { preserveState: false });

    const columns = [
        {
            accessorKey: 'visit_number',
            header: 'Visit',
            cell: ({ row }) => (
                <span className="font-mono text-xs font-semibold">{row.original.visit_number}</span>
            ),
        },
        {
            accessorKey: 'arrived_at',
            header: 'Arrived',
            cell: ({ row }) => (
                <span className="whitespace-nowrap">{formatDateTime(row.original.arrived_at)}</span>
            ),
        },
        {
            accessorKey: 'visit_type',
            header: 'Type',
            cell: ({ row }) => (
                <Badge variant={TYPE_VARIANTS[row.original.visit_type] ?? 'secondary'}>
                    {row.original.visit_type.replace('_', ' ')}
                </Badge>
            ),
        },
        {
            accessorKey: 'doctor',
            header: 'Doctor',
            cell: ({ row }) => row.original.doctor ?? <span className="text-muted-foreground">—</span>,
        },
        {
            accessorKey: 'appointment_number',
            header: 'Booking',
            cell: ({ row }) => row.original.appointment_number
                ? <span className="font-mono text-xs">{row.original.appointment_number}</span>
                : <span className="text-muted-foreground">—</span>,
        },
        {
            accessorKey: 'journey',
            header: 'Queue journey',
            cell: ({ row }) => (
                <div className="flex flex-wrap items-center gap-1">
                    {row.original.journey.length === 0
                        ? <span className="text-muted-foreground">—</span>
                        : row.original.journey.map((t, i) => (
                            <span key={i} className="flex items-center gap-1">
                                {i > 0 && <ArrowRight className="h-3 w-3 text-muted-foreground" />}
                                <span className={cn(
                                    'rounded px-1.5 py-0.5 font-mono text-[11px] font-semibold',
                                    TOKEN_TONES[t.status] ?? 'bg-slate-100 text-slate-600',
                                )}>
                                    {t.label}
                                </span>
                            </span>
                        ))}
                </div>
            ),
        },
        {
            accessorKey: 'status',
            header: 'Status',
            cell: ({ row }) => <VisitStatusBadge status={row.original.status} />,
        },
        {
            accessorKey: 'duration',
            header: 'Duration',
            cell: ({ row }) => row.original.duration ?? <span className="text-muted-foreground">—</span>,
        },
        {
            accessorKey: 'detail',
            header: 'Detail',
            cell: ({ row }) => row.original.detail
                ? <span className="line-clamp-2 max-w-48 text-xs text-muted-foreground">{row.original.detail}</span>
                : <span className="text-muted-foreground">—</span>,
        },
    ];

    return (
        <AppLayout
            title="Visit history"
            description="Every encounter this facility has had with a patient — newest first."
            breadcrumbs={[{ label: 'Visits' }, { label: 'Visit history' }]}
        >
            <div className="space-y-6">
                <Section title="Find a patient">
                    <FormField
                        label="Patient"
                        hint="Search by name, MRN or phone — this facility only."
                        className="max-w-xl"
                    >
                        <PatientSearch
                            results={results}
                            onSearch={search}
                            onSelect={(p) => { setResults([]); openPatient(p); }}
                        />
                    </FormField>
                </Section>

                {patient ? (
                    <>
                        <section className="rounded-lg border bg-white p-6 shadow-sm">
                            <div className="flex flex-wrap items-center justify-between gap-4">
                                <div className="flex items-center gap-3">
                                    <HistoryIcon className="h-5 w-5 text-[#0d4f43]" />
                                    <div>
                                        <Link
                                            href={url(`patients/${patient.id}`)}
                                            className="font-semibold text-[#0d4f43] hover:underline"
                                        >
                                            {patient.name}
                                        </Link>
                                        <div className="text-sm text-muted-foreground">
                                            {patient.mrn}
                                            {patient.age ? ` · ${patient.age}` : ''}
                                            {patient.sex ? ` · ${patient.sex}` : ''}
                                            {patient.phone ? ` · ${patient.phone}` : ''}
                                        </div>
                                    </div>
                                </div>
                                {stats && (
                                    <div className="flex gap-2">
                                        <Stat label="Visits" value={stats.total} />
                                        <Stat label="Completed" value={stats.completed} />
                                        <Stat label="Cancelled" value={stats.cancelled} />
                                    </div>
                                )}
                            </div>
                        </section>

                        <Section title="Encounters">
                            <DataTable
                                columns={columns}
                                data={visits}
                                searchPlaceholder="Search visit, doctor, booking…"
                            />
                        </Section>
                    </>
                ) : (
                    <section className="flex flex-col items-center gap-3 rounded-lg border border-dashed bg-white px-6 py-16 text-center shadow-sm">
                        <Ticket className="h-8 w-8 text-muted-foreground/50" />
                        <p className="text-sm text-muted-foreground">
                            Pick a patient above to see their visit history at this facility.
                        </p>
                    </section>
                )}
            </div>
        </AppLayout>
    );
}
