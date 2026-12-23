import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { Lock, Pill, ShoppingCart, Syringe, TriangleAlert, Undo2, XCircle } from 'lucide-react';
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
} from '@/src/components/ui/dialogs/dialog';
import { EmptyState } from '@/src/components/ui/feedback';
import { DateRangePicker } from '@/src/components/ui/inputs';
import { FormField } from '@/src/components/ui/forms';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDateTime, formatNumber } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const inputClass = 'h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm';

/** B8.1 — the prescription queue. Signed and part-dispensed Rxs for
 *  this branch's pharmacy store, oldest first. Flags surface C-2/C-8
 *  warnings before the desk opens. Below: counter sales billed and
 *  awaiting payment (B8.3 — collect at Payments first), then recent
 *  dispensations for returns (B8.5) and voids (B8.2 void). */
export default function Queue({ rows, recent, filters, returnReasons, hasStore, pendingSales = [], staffOptions = [] }) {
    const { can } = usePermissions();
    const [ret, setRet] = useState(null); // {item, disp}
    const [retForm, setRetForm] = useState({ quantity: '', return_reason_id: '' });
    const [cancelDisp, setCancelDisp] = useState(null);
    const [cancelReason, setCancelReason] = useState('');
    const [dispenseSale, setDispenseSale] = useState(null); // pending-sale row for the witness dialog
    const [saleWitness, setSaleWitness] = useState({ witness_id: '', witness_password: '' });

    const submitReturn = () => router.post(url(`pharmacy/items/${ret.item.id}/return`), {
        quantity: parseFloat(retForm.quantity),
        return_reason_id: retForm.return_reason_id,
    }, { preserveScroll: true, onSuccess: () => { setRet(null); setRetForm({ quantity: '', return_reason_id: '' }); } });

    const submitCancel = () => router.post(url(`pharmacy/dispensations/${cancelDisp.id}/cancel`), {
        reason: cancelReason,
    }, { preserveScroll: true, onSuccess: () => { setCancelDisp(null); setCancelReason(''); } });

    const handOver = (sale) => sale.controlled
        ? setDispenseSale(sale) // controlled → witness dialog first
        : router.post(url(`pharmacy/sales/${sale.id}/dispense`), {}, { preserveScroll: true });
    const submitHandover = () => router.post(url(`pharmacy/sales/${dispenseSale.id}/dispense`), {
        witness_id: saleWitness.witness_id || null,
        witness_password: saleWitness.witness_password || null,
    }, { preserveScroll: true, onSuccess: () => { setDispenseSale(null); setSaleWitness({ witness_id: '', witness_password: '' }); } });
    const flagCell = (rx) => (
        <div className="flex flex-wrap gap-1">
            {rx.flags.allergy && (
                <Badge variant="destructive" className="text-[10px]">allergy</Badge>
            )}
            {rx.flags.pregnancy && (
                <Badge variant="warning" className="text-[10px]">pregnancy</Badge>
            )}
            {rx.flags.controlled && (
                <Badge variant="outline" className="text-[10px] text-violet-700 border-violet-300">controlled</Badge>
            )}
            {!rx.flags.allergy && !rx.flags.pregnancy && !rx.flags.controlled && (
                <span className="text-xs text-muted-foreground">—</span>
            )}
        </div>
    );

    const columns = [
        {
            accessorKey: 'patient',
            header: 'Patient',
            cell: ({ row }) => (
                <div className="flex flex-col">
                    <span className="font-medium">{row.original.patient}</span>
                    <span className="font-mono text-xs text-muted-foreground">{row.original.mrn ?? '—'}</span>
                </div>
            ),
        },
        {
            accessorKey: 'prescriber',
            header: 'Prescriber',
            cell: ({ getValue }) => <span className="text-sm">{getValue() ?? '—'}</span>,
        },
        {
            accessorKey: 'signed_at',
            header: 'Signed',
            cell: ({ getValue }) => (
                <span className="text-xs text-muted-foreground">{formatDateTime(getValue())}</span>
            ),
        },
        {
            accessorKey: 'items',
            header: 'Lines',
            cell: ({ row }) => (
                <span className="text-sm">{row.original.items} · {formatNumber(row.original.remaining)} units left</span>
            ),
        },
        {
            accessorKey: 'status',
            header: 'Status',
            cell: ({ getValue }) => (
                <Badge variant={getValue() === 'part_dispensed' ? 'warning' : 'success'}>
                    {getValue() === 'part_dispensed' ? 'PART' : 'QUEUED'}
                </Badge>
            ),
        },
        {
            id: 'bill',
            header: 'Bill',
            cell: ({ row }) => {
                const b = row.original.bill;
                if (!b) {
                    return <span className="text-xs text-muted-foreground">—</span>;
                }
                if (b.payer === 'sponsor') {
                    return <Badge variant="outline" className="text-[10px]">SPONSOR</Badge>;
                }
                if (b.status === 'paid' || b.status === 'cancelled') {
                    return <Badge variant="success" className="text-[10px]">PAID</Badge>;
                }
                return (
                    <Badge variant="destructive" className="text-[10px]">
                        {b.status === 'part_paid' ? 'PART PAID' : 'UNPAID'}
                    </Badge>
                );
            },
        },
        {
            id: 'flags',
            header: 'Flags',
            cell: ({ row }) => flagCell(row.original),
        },
        {
            id: 'actions',
            header: '',
            cell: ({ row }) => {
                const b = row.original.bill;
                const unpaid = b && b.payer === 'patient' && !['paid', 'cancelled'].includes(b.status);
                return (
                    <div className="flex justify-end">
                        {unpaid ? (
                            <Button size="sm" variant="outline" disabled
                                title={`${b.number} is ${b.status.replace('_', ' ')} — the patient settles it at Payments first.`}>
                                <Lock className="h-4 w-4" /> Pay first
                            </Button>
                        ) : (
                            <Button asChild size="sm">
                                <Link href={url(`pharmacy/prescriptions/${row.original.id}`)}>
                                    <Pill className="h-4 w-4" /> Dispense
                                </Link>
                            </Button>
                        )}
                    </div>
                );
            },
        },
    ];

    return (
        <AppLayout
            title="Prescription queue"
            description="Signed prescriptions awaiting dispensing — the meds bill must be settled at Payments before a line dispenses."
            breadcrumbs={[{ label: 'Pharmacy' }, { label: 'Queue' }]}
        >
            <div className="mb-4 grid grid-cols-2 gap-4 md:grid-cols-4">
                <StatCard title="In queue" value={rows.length} icon={Syringe} />
                <StatCard title="Flagged" value={rows.filter((r) => r.flags.allergy || r.flags.pregnancy).length} icon={TriangleAlert} />
            </div>

            {!hasStore && (
                <div className="mb-4 rounded-md border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-800">
                    No active pharmacy store is configured for this branch — configure one under
                    Masters → Stores (A2.8) with store type <strong>pharmacy</strong> before dispensing.
                </div>
            )}

            <Section title={`Awaiting dispensing (${rows.length})`}>
                {rows.length === 0 ? (
                    <EmptyState
                        icon={Pill}
                        title="Queue is empty"
                        description="Signed prescriptions appear here the moment a prescriber signs them in consultation."
                    />
                ) : (
                    <DataTable columns={columns} data={rows} pageSize={15}
                        searchPlaceholder="Search patient, MRN or prescriber…" />
                )}
            </Section>

            {pendingSales.length > 0 && (
                <Section title={`Counter sales awaiting payment (${pendingSales.length})`} className="mt-6"
                    description="Billed at the counter — the invoice settles at Payments first, then the pharmacist hands the goods over here.">
                    <div className="space-y-2">
                        {pendingSales.map((s) => {
                            const settled = s.invoice && (s.invoice.payer !== 'patient' || s.invoice.status === 'paid');
                            return (
                                <div key={s.id} className="flex flex-wrap items-center gap-2 rounded-md border p-3 text-sm">
                                    <span className="font-mono font-medium">{s.number}</span>
                                    <span>{s.buyer}</span>
                                    <span className="text-xs text-muted-foreground">
                                        {s.items} line{s.items === 1 ? '' : 's'} · {formatDateTime(s.created_at)}
                                    </span>
                                    {s.controlled && (
                                        <Badge variant="outline" className="text-[10px] text-violet-700 border-violet-300">controlled</Badge>
                                    )}
                                    {s.invoice && (
                                        <Badge variant={settled ? 'success' : 'destructive'} className="text-[10px]">
                                            {s.invoice.payer !== 'patient' ? 'SPONSOR' : s.invoice.status.replace('_', ' ').toUpperCase()}
                                        </Badge>
                                    )}
                                    <div className="ml-auto flex items-center gap-2">
                                        {settled ? (
                                            can('B8.3.create') && (
                                                <Button size="sm" onClick={() => handOver(s)}>
                                                    <ShoppingCart className="h-4 w-4" /> Hand over
                                                </Button>
                                            )
                                        ) : (
                                            <Button size="sm" variant="outline" disabled
                                                title={`${s.invoice?.number ?? 'Bill'} is unpaid — the buyer settles at Payments first.`}>
                                                <Lock className="h-4 w-4" /> Pay first
                                            </Button>
                                        )}
                                        {can('B8.2.void') && (
                                            <button type="button"
                                                className="inline-flex items-center gap-1 text-xs text-red-700 underline"
                                                onClick={() => setCancelDisp(s)}>
                                                <XCircle className="h-3.5 w-3.5" /> void
                                            </button>
                                        )}
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                </Section>
            )}

            <Section title={`Recent dispensations (${recent.length})`} className="mt-6"
                description="Completed issues — return stock per line (B8.5) or void the whole document (B8.2)."
                actions={(
                    <DateRangePicker className="w-72" value={{ from: filters?.from ?? '', to: filters?.to ?? '' }}
                        onChange={(r) => router.get(url('pharmacy'), {
                            from: r.from || undefined, to: r.to || undefined,
                        }, { preserveState: true, preserveScroll: true })} />
                )}>
                {recent.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {filters?.from || filters?.to ? 'Nothing dispensed in the picked window.' : 'Nothing dispensed yet.'}
                    </p>
                ) : (
                    <div className="space-y-2">
                        {recent.map((d) => (
                            <div key={d.id} className="rounded-md border p-3">
                                <div className="flex flex-wrap items-center gap-2 text-sm">
                                    <span className="font-mono font-medium">{d.number}</span>
                                    <span>{d.patient}</span>
                                    {d.mrn && <Badge variant="outline">{d.mrn}</Badge>}
                                    <span className="text-xs text-muted-foreground">
                                        {formatDateTime(d.at)} · {d.pharmacist ?? '—'}
                                        {d.invoice && can('B9.3.view') ? (
                                            <>
                                                {' · '}
                                                <Link href={url(`payments/invoices/${d.invoice_id}`)}
                                                    className="underline decoration-dotted">
                                                    {d.invoice}
                                                </Link>
                                                {` (${d.invoice_status})`}
                                            </>
                                        ) : d.invoice ? ` · ${d.invoice} (${d.invoice_status})` : ''}
                                    </span>
                                    {can('B8.2.void') && (
                                        <button type="button"
                                            className="ml-auto inline-flex items-center gap-1 text-xs text-red-700 underline"
                                            onClick={() => setCancelDisp(d)}>
                                            <XCircle className="h-3.5 w-3.5" /> void
                                        </button>
                                    )}
                                </div>
                                <div className="mt-2 space-y-1">
                                    {d.items.map((i) => {
                                        const left = i.quantity - i.returned_qty;
                                        return (
                                            <div key={i.id} className="flex items-center gap-3 text-sm">
                                                <span className="flex-1">
                                                    {i.drug}
                                                    <span className="ml-2 text-xs text-muted-foreground">
                                                        {formatNumber(i.quantity)} issued
                                                        {i.returned_qty > 0 && ` · ${formatNumber(i.returned_qty)} returned`}
                                                    </span>
                                                </span>
                                                {i.status === 'returned' && <Badge variant="outline">RETURNED</Badge>}
                                                {can('B8.5.create') && left > 0 && (
                                                    <button type="button"
                                                        className="inline-flex items-center gap-1 text-xs text-muted-foreground underline"
                                                        onClick={() => {
                                                            setRet({ item: i, disp: d });
                                                            setRetForm({ quantity: left, return_reason_id: '' });
                                                        }}>
                                                        <Undo2 className="h-3.5 w-3.5" /> return
                                                    </button>
                                                )}
                                            </div>
                                        );
                                    })}
                                </div>
                            </div>
                        ))}
                    </div>
                )}
            </Section>

            <Dialog open={!!ret} onOpenChange={(v) => !v && setRet(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Return — {ret?.item.drug}</DialogTitle>
                        <DialogDescription>
                            {ret && `${formatNumber(ret.item.quantity - ret.item.returned_qty)} units still held by the patient. `}
                            The reason decides: restockable reasons re-shelf into the original
                            batch, others write the stock off (B8.5).
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <FormField label="Quantity" required>
                            <input type="number" step="any" min="0"
                                max={ret ? ret.item.quantity - ret.item.returned_qty : 0}
                                value={retForm.quantity} className={inputClass}
                                onChange={(e) => setRetForm((f) => ({ ...f, quantity: e.target.value }))} />
                        </FormField>
                        <FormField label="Return reason" required hint="I-5 — master reasons only">
                            <SearchableSelect value={retForm.return_reason_id} placeholder="— reason —"
                                onChange={(v) => setRetForm((f) => ({ ...f, return_reason_id: v }))}
                                options={returnReasons.map((r) => ({
                                    value: r.id,
                                    label: `${r.name}${r.restock ? ' (re-shelves)' : ' (write-off)'}`,
                                }))} />
                        </FormField>
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setRet(null)}>Cancel</Button>
                        <Button onClick={submitReturn}
                            disabled={!(parseFloat(retForm.quantity) > 0) || !retForm.return_reason_id}>
                            Post return
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={!!dispenseSale} onOpenChange={(v) => !v && setDispenseSale(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Hand over — {dispenseSale?.number}</DialogTitle>
                        <DialogDescription>
                            This sale contains a controlled drug — a different active user must
                            countersign the physical handover (Z-4). The register stamps it.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <FormField label="Witness" required>
                            <SearchableSelect value={saleWitness.witness_id} placeholder="— user —"
                                onChange={(v) => setSaleWitness((w) => ({ ...w, witness_id: v }))}
                                options={(staffOptions ?? []).map((u) => ({ value: u.id, label: u.name }))} />
                        </FormField>
                        <FormField label="Witness password" required>
                            <input type="password" value={saleWitness.witness_password} className={inputClass}
                                onChange={(e) => setSaleWitness((w) => ({ ...w, witness_password: e.target.value }))} />
                        </FormField>
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDispenseSale(null)}>Back</Button>
                        <Button onClick={submitHandover}
                            disabled={!saleWitness.witness_id || !saleWitness.witness_password.trim()}>
                            Sign &amp; hand over
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={!!cancelDisp} onOpenChange={(v) => !v && setCancelDisp(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Void {cancelDisp?.number}?</DialogTitle>
                        <DialogDescription>
                            Returns all un-returned stock to its pick batches, rolls the
                            prescription lines back to issuable and cancels the invoice
                            (fails if the invoice has payments — refund instead). A reason
                            is mandatory (U-2).
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Cancellation reason" required>
                        <input value={cancelReason} maxLength={300} className={inputClass}
                            onChange={(e) => setCancelReason(e.target.value)} />
                    </FormField>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setCancelDisp(null)}>Keep</Button>
                        <Button variant="destructive" onClick={submitCancel} disabled={!cancelReason.trim()}>
                            Void dispensation
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
