import { useMemo, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { Plus, Undo2, Wallet } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import {
    Dialog, DialogContent, DialogDescription, DialogFooter,
    DialogHeader, DialogTitle,
} from '@/src/components/ui/dialogs';
import { FormField } from '@/src/components/ui/forms';
import { EmptyState } from '@/src/components/ui/feedback';
import { DateRangePicker } from '@/src/components/ui/inputs';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { PatientSearch } from '@/src/components/medical/patient';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

const inputClass = 'h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm';
const statusVariant = { posted: 'success', exhausted: 'secondary', reversed: 'destructive' };

/** B9.11 — deposits / advances: money held on account for a patient
 *  (not a bill yet). Collection binds the cashier's open shift (F-6);
 *  balances derive from application legs (F-10); reversal is a status
 *  change by a second user (F-1/Z-4), never a delete. */
export default function DepositsIndex({ rows, filters, stats, paymentMethods, referenceRequired }) {
    const { can, user } = usePermissions();
    const [clientRef] = useState(() => crypto.randomUUID());
    const [collectOpen, setCollectOpen] = useState(false);
    const [patient, setPatient] = useState(null);
    const [patientResults, setPatientResults] = useState([]);
    const [form, setForm] = useState({ amount: '', method: 'cash', reference: '' });
    const [reverseTarget, setReverseTarget] = useState(null);
    const [reverseReason, setReverseReason] = useState('');

    const apply = (over = {}) => router.get(url('billing/deposits'), {
        status: over.status ?? filters?.status ?? 'open',
        from: 'from' in over ? (over.from || undefined) : (filters?.from || undefined),
        to: 'to' in over ? (over.to || undefined) : (filters?.to || undefined),
    }, { preserveState: true, preserveScroll: true });

    const needsReference = useMemo(() => referenceRequired.includes(form.method), [form.method, referenceRequired]);
    const collectValid = patient && parseFloat(form.amount) > 0 && form.method
        && (!needsReference || form.reference.trim());

    const searchPatients = async (q) => {
        const res = await fetch(`${url('billing/deposits/patient-search')}?q=${encodeURIComponent(q)}`);
        setPatientResults((await res.json()).rows ?? []);
    };

    const submit = () => router.post(url('billing/deposits'), {
        patient_id: patient.id,
        amount: parseFloat(form.amount),
        method: form.method,
        reference: form.reference.trim() || null,
        client_ref: clientRef,
    }, {
        onSuccess: () => {
            setCollectOpen(false); setPatient(null);
            setForm({ amount: '', method: 'cash', reference: '' });
        },
    });

    const submitReverse = () => router.post(url(`billing/deposits/${reverseTarget.id}/reverse`), {
        reason: reverseReason,
    }, { preserveScroll: true, onSuccess: () => { setReverseTarget(null); setReverseReason(''); } });

    const columns = [
        { accessorKey: 'number', header: 'Deposit', cell: ({ getValue }) => <span className="font-mono text-xs font-semibold">{getValue()}</span> },
        {
            accessorKey: 'patient', header: 'Patient',
            cell: ({ row }) => (
                <div>
                    <div className="font-medium">{row.original.patient}</div>
                    {row.original.mrn && <div className="text-xs text-muted-foreground font-mono">{row.original.mrn}</div>}
                </div>
            ),
        },
        { accessorKey: 'amount', header: 'Taken', cell: ({ getValue }) => <MoneyDisplay amount={getValue()} /> },
        {
            accessorKey: 'applied', header: 'Applied',
            cell: ({ getValue }) => getValue() > 0 ? <MoneyDisplay amount={getValue()} /> : <span className="text-xs text-muted-foreground">—</span>,
        },
        {
            accessorKey: 'remaining', header: 'Remaining',
            cell: ({ getValue }) => getValue() > 0
                ? <span className="font-medium text-emerald-700"><MoneyDisplay amount={getValue()} /></span>
                : <MoneyDisplay amount={getValue()} />,
        },
        {
            accessorKey: 'method', header: 'Method',
            cell: ({ row }) => (
                <span className="capitalize text-sm">{row.original.method}
                    {row.original.reference && <span className="ml-1 text-xs text-muted-foreground">({row.original.reference})</span>}
                </span>
            ),
        },
        { accessorKey: 'received_by', header: 'Received by', cell: ({ getValue }) => <span className="text-xs">{getValue()}</span> },
        { accessorKey: 'received_at', header: 'At', cell: ({ getValue }) => <span className="text-xs">{formatDateTime(getValue())}</span> },
        {
            accessorKey: 'status', header: 'Status',
            cell: ({ row }) => (
                <Badge variant={statusVariant[row.original.status] ?? 'outline'}
                    title={row.original.reversed_reason ?? undefined}>
                    {row.original.status}
                </Badge>
            ),
        },
        {
            id: 'actions', header: '',
            cell: ({ row }) => (
                <div className="flex justify-end">
                    {can('B9.11.void') && row.original.status === 'posted'
                        && row.original.applied <= 0.005
                        && row.original.received_by_id !== user?.id && (
                        <Button size="sm" variant="ghost" title="Reverse deposit"
                            onClick={() => setReverseTarget(row.original)}>
                            <Undo2 className="h-4 w-4 text-red-600" />
                        </Button>
                    )}
                </div>
            ),
        },
    ];

    return (
        <AppLayout
            title="Deposits & advances"
            description="B9.11 — money held on account. Apply it to an open invoice from the invoice's document page."
            breadcrumbs={[{ label: 'Billing' }, { label: 'Deposits' }]}
        >
            <div className="mb-4 grid grid-cols-3 gap-4">
                <StatCard title="Open deposits" value={stats.open} icon={Wallet} />
                <StatCard title="Money held" value={<MoneyDisplay amount={stats.held} />} icon={Wallet} />
                <StatCard title="Taken today" value={<MoneyDisplay amount={stats.taken_today} />} icon={Wallet} />
            </div>

            <div className="mb-3 flex items-center justify-between gap-2">
                <div className="flex gap-2">
                    {['open', 'posted', 'exhausted', 'reversed', 'all'].map((s) => (
                        <Button key={s} size="sm" variant={filters.status === s ? 'default' : 'outline'}
                            onClick={() => apply({ status: s })}>
                            {s === 'open' ? 'with money left' : s}
                        </Button>
                    ))}
                    <DateRangePicker className="w-72" value={{ from: filters?.from ?? '', to: filters?.to ?? '' }}
                        onChange={(r) => apply({ from: r.from, to: r.to })} />
                </div>
                {can('B9.11.create') && (
                    <Button size="sm" onClick={() => setCollectOpen(true)}>
                        <Plus className="h-4 w-4" /> Take deposit
                    </Button>
                )}
            </div>

            <Section title="Deposits" description="Apply a deposit onto an open invoice from that invoice's document page — it mints a 'deposit' receipt.">
                <DataTable columns={columns} data={rows} pageSize={15}
                    searchPlaceholder="Filter…"
                    empty={<EmptyState icon={Wallet} title="No deposits" description="Take an advance when a patient pays ahead — pre-op, admission float." />} />
            </Section>

            {/* Collect */}
            <Dialog open={collectOpen} onOpenChange={setCollectOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Take a deposit</DialogTitle>
                        <DialogDescription>
                            Money held on account — not yet a bill. Binds to your open cashier shift (F-6);
                            a retried submit replays the same deposit (V-8).
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Patient" required>
                        {patient ? (
                            <div className="flex items-center justify-between rounded-md border bg-muted/30 px-3 py-2">
                                <div className="text-sm">
                                    <span className="font-medium">{patient.name}</span>
                                    <span className="ml-3 font-mono text-xs">{patient.mrn}</span>
                                </div>
                                <Button size="sm" variant="ghost" onClick={() => setPatient(null)}>Change</Button>
                            </div>
                        ) : (
                            <PatientSearch results={patientResults} onSearch={searchPatients}
                                onSelect={setPatient} placeholder="Search by name, MRN or phone…" />
                        )}
                    </FormField>
                    <FormField label="Amount" required>
                        <input type="number" step="any" min="0" value={form.amount} className={inputClass}
                            onChange={(e) => setForm((f) => ({ ...f, amount: e.target.value }))} />
                    </FormField>
                    <FormField label="Method" required>
                        <SearchableSelect value={form.method}
                            onChange={(v) => setForm((f) => ({ ...f, method: v }))}
                            options={paymentMethods.filter((m) => m !== 'deposit').map((m) => ({ value: m, label: m[0].toUpperCase() + m.slice(1) }))} />
                    </FormField>
                    {needsReference && (
                        <FormField label="Transaction reference" required>
                            <input value={form.reference} maxLength={60} className={inputClass}
                                onChange={(e) => setForm((f) => ({ ...f, reference: e.target.value }))} />
                        </FormField>
                    )}
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setCollectOpen(false)}>Cancel</Button>
                        <Button onClick={submit} disabled={!collectValid}>Take deposit</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Reverse */}
            <Dialog open={!!reverseTarget} onOpenChange={() => setReverseTarget(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Reverse {reverseTarget?.number}</DialogTitle>
                        <DialogDescription>
                            F-1 status change — the deposit stays as reversed history. Only an untouched
                            deposit reverses; applied money unwinds via the invoice's receipt reversal.
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Reason" required>
                        <input value={reverseReason} maxLength={300} className={inputClass}
                            onChange={(e) => setReverseReason(e.target.value)} />
                    </FormField>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setReverseTarget(null)}>Keep deposit</Button>
                        <Button variant="destructive" onClick={submitReverse} disabled={reverseReason.trim().length < 3}>
                            Reverse deposit
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
