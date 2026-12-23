import { useRef, useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import {
    Ban,
    ClipboardList,
    Scissors,
    TriangleAlert,
    UserPlus,
    X,
} from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { PatientSearch } from '@/src/components/medical/patient';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import {
    Dialog, DialogContent, DialogDescription, DialogFooter,
    DialogHeader, DialogTitle,
} from '@/src/components/ui/dialogs';
import { FormField } from '@/src/components/ui/forms';
import { Input } from '@/src/components/ui/inputs';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatCurrency } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

const inputClass = 'h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm';

const PRIORITY_VARIANT = { stat: 'destructive', urgent: 'warning', routine: 'outline' };
const STATUS_LABEL = {
    ordered: 'Ordered', scheduled: 'Booked', in_progress: 'In progress',
    done: 'Done', completed: 'Completed', cancelled: 'Cancelled',
};
const STATUS_VARIANT = {
    ordered: 'warning', scheduled: 'warning', in_progress: 'info',
    done: 'success', completed: 'success', cancelled: 'destructive',
};
const BILL_LABEL = {
    unpaid: 'Unpaid — cashier first', part_paid: 'Part paid — cashier first',
    paid: 'Paid', cancelled: 'Bill voided',
};
const BILL_VARIANT = {
    unpaid: 'warning', part_paid: 'warning', paid: 'success', cancelled: 'outline',
};

/** B4.7 — walk-in procedure request: the desk raises a requisition
 *  for a patient who came straight to the procedure room. Behind the
 *  request a shell visit + encounter carries the order's lineage; the
 *  bill posts with the order and the procedure lands in the room
 *  worklist's to-schedule lane once the bill settles. */
export default function WalkIn({ orders, genders = [], anesthesiaOptions = [] }) {
    const { can } = usePermissions();

    const [buyerType, setBuyerType] = useState('patient');
    const [patient, setPatient] = useState(null);
    const [buyer, setBuyer] = useState({ first_name: '', middle_name: '', last_name: '', age: '', gender_id: '' });
    const [patientResults, setPatientResults] = useState([]);
    const [query, setQuery] = useState('');
    const [options, setOptions] = useState([]);
    const [picked, setPicked] = useState([]);
    const lineKey = useRef(0);
    const [cancelTarget, setCancelTarget] = useState(null);
    const [cancelReason, setCancelReason] = useState('');

    const form = useForm({
        buyer_type: 'patient', patient_id: '', priority: 'routine', clinical_note: '', procedures: [],
    });

    const searchPatients = async (q) => {
        const res = await fetch(url(`procedure-room/walk-in/patients?q=${encodeURIComponent(q)}`));
        const json = await res.json();
        setPatientResults(json.rows ?? []);
    };

    const searchProcedures = (q) => {
        setQuery(q);
        if (q.trim().length < 2) { setOptions([]); return; }
        fetch(`${url('procedure-room/walk-in/procedures')}?q=${encodeURIComponent(q)}`)
            .then((r) => r.json())
            .then(setOptions);
    };

    const pickProcedure = (t) => {
        // Every pick is its own line — the same procedure can repeat on
        // a different site (left + right forearm), matching the
        // server's (procedure, site) uniqueness rule. Lines key off a
        // uid, not the procedure id, so repeats coexist.
        setPicked((p) => [...p, { ...t, site: '', anesthesia: '', key: ++lineKey.current }]);
        setQuery('');
        setOptions([]);
    };
    const procField = (key, k, v) => setPicked((p) => p.map((t) => (t.key === key ? { ...t, [k]: v } : t)));
    const dropProc = (key) => setPicked((p) => p.filter((t) => t.key !== key));

    // Two lines carrying the same procedure AND the same site would
    // fail the server's uniqueness check — flag them before the
    // round-trip.
    const seenKeys = new Set();
    const dupKeys = new Set();
    picked.forEach((t) => {
        const k = `${t.id}:${(t.site || '').trim().toLowerCase()}`;
        if (seenKeys.has(k)) dupKeys.add(k);
        seenKeys.add(k);
    });
    const hasDupes = dupKeys.size > 0;
    const isDup = (t) => dupKeys.has(`${t.id}:${(t.site || '').trim().toLowerCase()}`);

    const buyerValid = buyerType === 'patient'
        ? !!patient
        : !!(buyer.first_name.trim() && buyer.last_name.trim() && buyer.gender_id);

    const submit = () => {
        if (hasDupes) return;
        // transform, not setData — a setData + post in the same tick
        // can race and post the pre-set snapshot.
        form.transform(() => ({
            buyer_type: buyerType,
            patient_id: buyerType === 'patient' ? patient?.id ?? '' : '',
            buyer_first_name: buyerType === 'walkin' ? buyer.first_name.trim() : '',
            buyer_middle_name: buyerType === 'walkin' ? buyer.middle_name.trim() : '',
            buyer_last_name: buyerType === 'walkin' ? buyer.last_name.trim() : '',
            buyer_age: buyerType === 'walkin' && buyer.age !== '' ? buyer.age : '',
            buyer_gender_id: buyerType === 'walkin' ? buyer.gender_id : '',
            priority: form.data.priority,
            clinical_note: form.data.clinical_note,
            procedures: picked.map((t) => ({
                procedure_id: t.id,
                site: t.site?.trim() || null,
                anesthesia: t.anesthesia || null,
            })),
        }));
        form.post(url('procedure-room/walk-in'), {
            preserveScroll: true,
            onSuccess: () => {
                setPicked([]); setPatient(null); setPatientResults([]);
                setBuyer({ first_name: '', middle_name: '', last_name: '', age: '', gender_id: '' });
                form.reset();
            },
        });
    };

    const submitCancel = () => router.post(
        url(`procedure-room/walk-in/${cancelTarget.id}/cancel`),
        { reason: cancelReason || null },
        { preserveScroll: true, onSuccess: () => { setCancelTarget(null); setCancelReason(''); } });

    const orderTotal = picked.reduce((s, t) => s + (t.price ?? 0), 0);

    // Live procedures only — a cancelled line drops out and a
    // cancelled order contributes nothing (same sum rules as the
    // consult chart).
    const liveTotal = (o) => o.status === 'cancelled' ? 0
        : o.procedures.reduce((a, s) => a + (s.status !== 'cancelled' ? (s.price ?? 0) : 0), 0);
    const grandTotal = orders.reduce((a, o) => a + liveTotal(o), 0);

    const columns = [
        {
            accessorKey: 'patient', header: 'Patient',
            cell: ({ row }) => row.original.patient ? (
                <div className="flex flex-col">
                    <span className="font-medium">
                        {row.original.patient.name}
                        {row.original.patient.walkin &&
                            <Badge variant="secondary" className="ml-1.5 px-1 text-[9px]">WALK-IN</Badge>}
                    </span>
                    <span className="text-xs text-muted-foreground">
                        {row.original.patient.mrn ?? 'unregistered'} · {row.original.visit_number}
                    </span>
                </div>
            ) : '—',
        },
        {
            accessorKey: 'procedures', header: 'Procedures',
            cell: ({ row }) => (
                <div className="flex flex-col gap-1">
                    <div className="flex flex-wrap gap-1">
                        {row.original.procedures.map((s) => (
                            <Badge key={s.id} variant={s.status === 'cancelled' ? 'destructive' : 'secondary'}
                                className="gap-1 text-[10px]">
                                {s.name}{s.site ? ` (${s.site})` : ''}
                                {s.anesthesia ? ` · ${s.anesthesia}` : ''}
                                {s.theatre && ' · theatre'}
                                {s.status !== 'cancelled' && s.price != null &&
                                    ` · ${formatCurrency(s.price)}`}
                                {s.status !== 'cancelled' && s.price == null &&
                                    ' · unpriced'}
                            </Badge>
                        ))}
                    </div>
                    {row.original.status !== 'cancelled' &&
                        row.original.procedures.some((s) => s.status !== 'cancelled') && (
                        <span className="text-[10px] text-muted-foreground">
                            Order total:
                            <span className="ml-1 font-semibold tabular-nums text-foreground">
                                {formatCurrency(liveTotal(row.original))}
                            </span>
                        </span>
                    )}
                </div>
            ),
        },
        {
            accessorKey: 'priority', header: 'Priority',
            cell: ({ row }) => (
                <Badge variant={PRIORITY_VARIANT[row.original.priority] ?? 'outline'} className="text-[10px]">
                    {row.original.priority?.toUpperCase()}
                </Badge>
            ),
        },
        {
            accessorKey: 'status', header: 'Status',
            cell: ({ row }) => (
                <Badge variant={STATUS_VARIANT[row.original.status] ?? 'outline'}>
                    {STATUS_LABEL[row.original.status] ?? row.original.status}
                </Badge>
            ),
        },
        {
            accessorKey: 'bill', header: 'Bill',
            cell: ({ row }) => row.original.bill ? (
                <div className="flex flex-col">
                    <Badge variant={BILL_VARIANT[row.original.bill.status] ?? 'outline'} className="w-fit text-[10px]">
                        {BILL_LABEL[row.original.bill.status] ?? row.original.bill.status}
                    </Badge>
                    <span className="mt-0.5 text-[10px] text-muted-foreground tabular-nums">
                        {row.original.bill.invoice} · {formatCurrency(row.original.bill.total)}
                    </span>
                </div>
            ) : <span className="text-xs text-muted-foreground">—</span>,
        },
        {
            accessorKey: 'ordered_at', header: 'Requested',
            cell: ({ row }) => (
                <div className="flex flex-col text-xs">
                    <span>{row.original.ordered_by}</span>
                    <span className="text-muted-foreground">{row.original.ordered_at}</span>
                </div>
            ),
        },
        {
            id: 'actions', header: '',
            cell: ({ row }) => can('B4.7.void') && row.original.status === 'ordered' && (
                <div className="flex justify-end">
                    <Button size="sm" variant="outline" onClick={() => setCancelTarget(row.original)}>
                        <Ban className="h-3.5 w-3.5" /> Void
                    </Button>
                </div>
            ),
        },
    ];

    return (
        <AppLayout
            title="Walk-in procedure request"
            description="A patient with no consult gets a procedure requisition directly — the request bills on creation and lands in the room worklist's to-schedule lane."
            breadcrumbs={[{ label: 'Procedures' }, { label: 'Walk-in request' }]}
        >
            <div className="space-y-6">
                {can('B4.7.create') && (
                    <Section title="New request" icon={UserPlus}>
                        <div className="space-y-3">
                            <div>
                                <div className="mb-3 inline-flex rounded-md border bg-muted/40 p-0.5">
                                    {[['patient', 'Registered patient'], ['walkin', 'Walk-in (no file)']].map(([v, label]) => (
                                        <button key={v} type="button" onClick={() => setBuyerType(v)}
                                            className={cn('rounded px-3 py-1.5 text-sm transition-colors',
                                                buyerType === v ? 'bg-[#0d6b58] text-white' : 'text-muted-foreground hover:text-foreground')}>
                                            {label}
                                        </button>
                                    ))}
                                </div>

                                {buyerType === 'patient' ? (
                                    <FormField label="Patient" required error={form.errors.patient_id}
                                        hint="Search by name, MRN or phone — this facility only. New patients register at Reception first.">
                                        <div className="space-y-2">
                                            <PatientSearch
                                                results={patientResults}
                                                onSearch={searchPatients}
                                                onSelect={(p) => { setPatient(p); form.setData('patient_id', p.id); }}
                                            />
                                            {patient && (
                                                <div className="flex items-center gap-2 rounded-md border bg-muted/40 px-3 py-2 text-sm">
                                                    <span className="font-medium">{patient.name}</span>
                                                    <Badge variant="outline">{patient.mrn}</Badge>
                                                    <span className="text-muted-foreground">{patient.phone}</span>
                                                    {patient.has_open_visit && (
                                                        <Badge variant="warning" className="gap-1 text-[10px]">
                                                            <TriangleAlert className="h-3 w-3" /> on an open visit
                                                        </Badge>
                                                    )}
                                                    <button type="button"
                                                        className="ml-auto text-xs text-muted-foreground underline"
                                                        onClick={() => { setPatient(null); form.setData('patient_id', ''); }}>
                                                        change
                                                    </button>
                                                </div>
                                            )}
                                        </div>
                                    </FormField>
                                ) : (
                                    <div className="grid gap-3 sm:grid-cols-3">
                                        <FormField label="First name" required error={form.errors.buyer_first_name}>
                                            <input value={buyer.first_name} maxLength={60} className={inputClass}
                                                onChange={(e) => setBuyer((b) => ({ ...b, first_name: e.target.value }))} />
                                        </FormField>
                                        <FormField label="Second name" error={form.errors.buyer_middle_name}>
                                            <input value={buyer.middle_name} maxLength={60} className={inputClass}
                                                onChange={(e) => setBuyer((b) => ({ ...b, middle_name: e.target.value }))} />
                                        </FormField>
                                        <FormField label="Last name" required error={form.errors.buyer_last_name}>
                                            <input value={buyer.last_name} maxLength={60} className={inputClass}
                                                onChange={(e) => setBuyer((b) => ({ ...b, last_name: e.target.value }))} />
                                        </FormField>
                                        <FormField label="Age" error={form.errors.buyer_age}>
                                            <input type="number" min="0" max="150" value={buyer.age} className={inputClass}
                                                onChange={(e) => setBuyer((b) => ({ ...b, age: e.target.value }))} />
                                        </FormField>
                                        <FormField label="Gender" required error={form.errors.buyer_gender_id}
                                            hint="Captured on the order — no file is created for a walk-in.">
                                            <SearchableSelect value={buyer.gender_id} placeholder="— gender —"
                                                onChange={(v) => setBuyer((b) => ({ ...b, gender_id: v }))}
                                                options={genders} />
                                        </FormField>
                                    </div>
                                )}
                            </div>

                            <div>
                                <Input
                                    value={query}
                                    onChange={(e) => searchProcedures(e.target.value)}
                                    placeholder="Search the procedure catalogue…"
                                />
                                {options.length > 0 && (
                                    <ul className="mt-1 max-h-44 overflow-y-auto rounded border bg-white">
                                        {options.map((t) => {
                                            const times = picked.filter((p) => p.id === t.id).length;
                                            return (
                                                <li key={t.id}>
                                                    <button type="button" onClick={() => pickProcedure(t)}
                                                        className="w-full px-3 py-1.5 text-left text-sm hover:bg-accent">
                                                        {t.name}
                                                        <span className="ml-1 font-mono text-[10px] text-muted-foreground">{t.code}</span>
                                                        <span className="ml-1 text-[10px] text-muted-foreground">
                                                            {t.category}
                                                            {t.duration ? ` · ${t.duration} min` : ''}
                                                            {t.theatre_required ? ' · theatre' : ''}
                                                            {t.consent_required ? ' · consent' : ''}
                                                        </span>
                                                        {t.price != null
                                                            ? <span className="ml-2 text-xs text-muted-foreground">· {formatCurrency(t.price)}</span>
                                                            : <span className="ml-2 text-[10px] text-amber-700">· unpriced</span>}
                                                        {times > 0 && (
                                                            <Badge variant="success" className="ml-2 px-1 text-[9px]">
                                                                on list{times > 1 ? ` ×${times}` : ''} — click to add again
                                                            </Badge>
                                                        )}
                                                    </button>
                                                </li>
                                            );
                                        })}
                                    </ul>
                                )}
                            </div>

                            {picked.length > 0 && (
                                <div className="space-y-1">
                                    <p className="text-[11px] font-medium uppercase tracking-wide text-muted-foreground">
                                        Procedures ({picked.length}) — search again to add more;
                                        the same procedure can repeat on a different site.
                                    </p>
                                    {picked.map((t) => (
                                        <div key={t.key} className={cn(
                                            'flex flex-wrap items-center gap-2 rounded border bg-white px-2.5 py-1.5',
                                            isDup(t) && 'border-red-400 bg-red-50/60',
                                        )}>
                                            <Badge variant="secondary" className="gap-1 text-xs">{t.name}</Badge>
                                            {t.price != null
                                                ? <Badge variant="outline" className="text-[10px] tabular-nums">{formatCurrency(t.price)}</Badge>
                                                : <Badge variant="warning" className="text-[10px]">no price</Badge>}
                                            <input className="h-7 w-36 rounded-md border border-input bg-white px-2 text-xs"
                                                value={t.site} maxLength={100} placeholder="site… e.g. left forearm"
                                                onChange={(e) => procField(t.key, 'site', e.target.value)} />
                                            <SearchableSelect className="h-7 w-32 text-xs" value={t.anesthesia}
                                                placeholder="anaesthesia…"
                                                onChange={(v) => procField(t.key, 'anesthesia', v)}
                                                options={anesthesiaOptions} />
                                            {isDup(t) && (
                                                <span className="text-[10px] text-red-600">same procedure + site</span>
                                            )}
                                            <button type="button" onClick={() => dropProc(t.key)}
                                                className="ml-auto text-muted-foreground hover:text-foreground">
                                                <X className="h-3.5 w-3.5" />
                                            </button>
                                        </div>
                                    ))}
                                </div>
                            )}

                            <div className="grid grid-cols-1 gap-2 sm:grid-cols-3">
                                <SearchableSelect value={form.data.priority}
                                    onChange={(v) => form.setData('priority', v)}
                                    options={[['routine', 'routine'], ['urgent', 'urgent'], ['stat', 'STAT']]} />
                                <div className="sm:col-span-2">
                                    <Input placeholder="Clinical note for the procedure room (optional)"
                                        value={form.data.clinical_note}
                                        onChange={(e) => form.setData('clinical_note', e.target.value)} />
                                </div>
                            </div>

                            {(form.errors.procedures || form.errors.priority || hasDupes) && (
                                <p className="text-xs text-red-600">
                                    {hasDupes
                                        ? 'Two lines carry the same procedure and site — set different sites or remove a line.'
                                        : (form.errors.procedures ?? form.errors.priority)}
                                </p>
                            )}
                            <div className="flex items-center gap-2">
                                <Button size="sm" onClick={submit}
                                    disabled={form.processing || !buyerValid || picked.length === 0 || hasDupes}>
                                    <Scissors className="h-4 w-4" /> Create request ({picked.length})
                                </Button>
                                {picked.length > 0 && (
                                    <span className="ml-auto text-xs text-muted-foreground">
                                        Order total:
                                        <span className="ml-1 font-semibold tabular-nums text-foreground">
                                            {formatCurrency(orderTotal)}
                                        </span>
                                    </span>
                                )}
                            </div>
                        </div>
                    </Section>
                )}

                <Section title="Today's walk-in requests" icon={ClipboardList} count={orders.length || null}>
                    {orders.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No walk-in requests yet today — they land here and on the room worklist's to-schedule lane.
                        </p>
                    ) : (
                        <>
                            <DataTable columns={columns} data={orders} pageSize={10}
                                searchPlaceholder="Search patient or procedure…" />
                            {grandTotal > 0 && (
                                <div className="mt-3 flex items-center justify-end gap-2 border-t pt-3 text-xs text-muted-foreground">
                                    Total across today's requests — the catalogue list price per live procedure.
                                    <span className="font-semibold tabular-nums text-foreground">
                                        {formatCurrency(grandTotal)}
                                    </span>
                                </div>
                            )}
                        </>
                    )}
                </Section>
            </div>

            {/* Void a still-pending request */}
            <Dialog open={!!cancelTarget} onOpenChange={(v) => !v && setCancelTarget(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Void walk-in request #{cancelTarget?.id}</DialogTitle>
                        <DialogDescription>
                            {cancelTarget?.patient?.name} · {cancelTarget?.visit_number} — procedures return
                            to nothing; an unpaid bill voids with it, a paid one stays for a refund.
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Reason" hint="Optional — audited either way">
                        <Input
                            value={cancelReason}
                            onChange={(e) => setCancelReason(e.target.value)}
                            maxLength={300}
                        />
                    </FormField>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setCancelTarget(null)}>Keep</Button>
                        <Button variant="destructive" onClick={submitCancel}>Void request</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
