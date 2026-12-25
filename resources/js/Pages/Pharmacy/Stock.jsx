import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { Boxes, PackagePlus, Repeat, TriangleAlert } from 'lucide-react';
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
import { FormField } from '@/src/components/ui/forms';
import { DatePicker, DateRangePicker, Input } from '@/src/components/ui/inputs';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatCurrency, formatNumber } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';


const EMPTY_RECEIVE = { drug_id: '', quantity: '', batch_no: '', expires_at: '', unit_cost: '', supplier_id: '', bin_id: '' };
const EMPTY_LEVEL = { drug_id: '', min_level: '', max_level: '' };
const EMPTY_ADJUST = { drug_id: '', pharmacy_batch_id: '', type: 'adjustment', direction: 'out', quantity: '', adjustment_reason_id: '', approver_id: '', note: '' };

/** B8.6 — the pharmacy shelf: per-drug balances derived from the
 *  append-only movement ledger (I-1), batches in FEFO order with
 *  expiry/quarantine state, plus receive + reasoned adjustments.
 *  Unit costs render only for B8.6.edit holders (I-8). */
export default function Stock({ store, drugs, movements, filters, drugOptions, supplierOptions, adjustmentReasons, approverOptions, binOptions, canCost }) {
    const { can } = usePermissions();
    const [receiveOpen, setReceiveOpen] = useState(false);
    const [receiveForm, setReceiveForm] = useState(EMPTY_RECEIVE);
    const [adjustOpen, setAdjustOpen] = useState(false);
    const [adjustForm, setAdjustForm] = useState(EMPTY_ADJUST);
    const [levelOpen, setLevelOpen] = useState(false);
    const [levelForm, setLevelForm] = useState(EMPTY_LEVEL);

    const adjustDrug = drugs.find((d) => d.id === adjustForm.drug_id);
    const adjustReason = adjustmentReasons.find((r) => r.id === adjustForm.adjustment_reason_id);

    const submitReceive = () => router.post(url('pharmacy/stock/receive'), {
        ...receiveForm,
        expires_at: receiveForm.expires_at || null,
        unit_cost: receiveForm.unit_cost !== '' ? receiveForm.unit_cost : null,
        supplier_id: receiveForm.supplier_id || null,
        bin_id: receiveForm.bin_id || null,
    }, { preserveScroll: true, onSuccess: () => { setReceiveOpen(false); setReceiveForm(EMPTY_RECEIVE); } });

    // A8.20 — per-store min/max; both blank clears the override.
    const openLevels = (d) => {
        setLevelForm({
            drug_id: d.id,
            min_level: d.min_level !== null && d.min_level !== undefined ? String(d.min_level) : '',
            max_level: d.max_level !== null && d.max_level !== undefined ? String(d.max_level) : '',
        });
        setLevelOpen(true);
    };
    const submitLevels = () => router.post(url('pharmacy/stock/levels'), {
        drug_id: levelForm.drug_id,
        min_level: levelForm.min_level !== '' ? levelForm.min_level : null,
        max_level: levelForm.max_level !== '' ? levelForm.max_level : null,
    }, { preserveScroll: true, onSuccess: () => { setLevelOpen(false); setLevelForm(EMPTY_LEVEL); } });

    const submitAdjust = () => router.post(url('pharmacy/stock/adjust'), {
        ...adjustForm,
        pharmacy_batch_id: adjustForm.pharmacy_batch_id || null,
        adjustment_reason_id: adjustForm.adjustment_reason_id || null,
        approver_id: adjustForm.approver_id || null,
        note: adjustForm.note || null,
    }, { preserveScroll: true, onSuccess: () => { setAdjustOpen(false); setAdjustForm(EMPTY_ADJUST); } });

    const quarantine = (batch, flag) => router.post(url(`pharmacy/batches/${batch.id}/quarantine`), {
        quarantined: flag,
    }, { preserveScroll: true });

    const drugColumns = [
        {
            accessorKey: 'label',
            header: 'Drug',
            cell: ({ row }) => (
                <div className="flex items-center gap-2">
                    <span className="font-medium">{row.original.label}</span>
                    {row.original.controlled && (
                        <Badge variant="outline" className="text-[10px] text-violet-700 border-violet-300">C-8</Badge>
                    )}
                </div>
            ),
        },
        {
            accessorKey: 'balance',
            header: 'On hand',
            cell: ({ row }) => (
                <span className={cn('font-semibold', row.original.low && 'text-red-700')}>
                    {formatNumber(row.original.balance)}
                </span>
            ),
        },
        {
            accessorKey: 'reorder_level',
            header: 'Reorder at',
            cell: ({ getValue }) => <span className="text-xs text-muted-foreground">{getValue() ?? '—'}</span>,
        },
        {
            accessorKey: 'low',
            header: 'Stock',
            cell: ({ row }) => (
                <div className="flex items-center gap-1.5">
                    {row.original.low
                        ? <Badge variant="destructive"><TriangleAlert className="mr-1 h-3 w-3" />LOW</Badge>
                        : <Badge variant="success">OK</Badge>}
                    {row.original.over && <Badge variant="warning">OVER</Badge>}
                    {can('B8.6.edit') && (
                        <button type="button" className="text-[10px] text-muted-foreground underline"
                            onClick={() => openLevels(row.original)}>levels</button>
                    )}
                </div>
            ),
        },
        {
            accessorKey: 'batches',
            header: 'Batches (FEFO order)',
            cell: ({ row }) => {
                const batches = row.original.batches;
                if (!batches.length) return <span className="text-xs text-muted-foreground">—</span>;
                return (
                    <div className="flex flex-wrap items-center gap-1">
                        {batches.map((b) => (
                            <span key={b.id} className="inline-flex items-center gap-1">
                                <Badge variant={b.quarantined ? 'destructive' : b.expired ? 'destructive' : 'outline'}
                                    className="text-[10px]">
                                    {b.batch_no} · {formatNumber(b.qty)}
                                    {b.bin ? ` · ${b.bin}` : ''}
                                    {b.expires_at ? ` · exp ${b.expires_at}` : ''}
                                    {b.quarantined ? ' · Q' : ''}
                                    {canCost && b.unit_cost !== null ? ` · ${formatCurrency(b.unit_cost)}` : ''}
                                </Badge>
                                {can('B8.6.edit') && !b.expired && (
                                    <button type="button"
                                        className="text-[10px] text-muted-foreground underline"
                                        onClick={() => quarantine(b, !b.quarantined)}>
                                        {b.quarantined ? 'release' : 'quarantine'}
                                    </button>
                                )}
                            </span>
                        ))}
                    </div>
                );
            },
        },
    ];

    const movementColumns = [
        { accessorKey: 'at', header: 'At', cell: ({ getValue }) => <span className="text-xs text-muted-foreground">{getValue()}</span> },
        { accessorKey: 'drug', header: 'Drug', cell: ({ getValue }) => <span className="font-medium">{getValue()}</span> },
        {
            accessorKey: 'type', header: 'Type',
            cell: ({ getValue }) => (
                <Badge variant={{
                    receipt: 'success', dispense: 'warning', issue: 'warning', return_in: 'success',
                    transfer_in: 'info', transfer_out: 'secondary',
                    return_writeoff: 'destructive', expiry_writeoff: 'destructive', adjustment: 'outline',
                }[getValue()] ?? 'outline'}>
                    {getValue().replace('_', ' ').toUpperCase()}
                </Badge>
            ),
        },
        {
            accessorKey: 'quantity', header: 'Qty',
            cell: ({ row }) => (
                <span className={cn('font-mono text-sm font-medium',
                    row.original.quantity > 0 ? 'text-emerald-700' : 'text-red-700')}>
                    {row.original.quantity > 0 ? '+' : ''}{formatNumber(row.original.quantity)}
                </span>
            ),
        },
        { accessorKey: 'batch', header: 'Batch', cell: ({ getValue }) => <span className="font-mono text-xs">{getValue() ?? '—'}</span> },
        { accessorKey: 'reason', header: 'Reason', cell: ({ getValue }) => <span className="block max-w-[240px] truncate text-xs text-muted-foreground">{getValue() ?? '—'}</span> },
        {
            accessorKey: 'source',
            header: 'Source',
            cell: ({ getValue }) => {
                const s = getValue();
                if (!s) return <span className="text-xs text-muted-foreground">—</span>;
                return s.url
                    ? <Link href={url(s.url)} className="font-mono text-xs text-blue-700 hover:underline">{s.label}</Link>
                    : <span className="font-mono text-xs text-muted-foreground">{s.label}</span>;
            },
        },
        { accessorKey: 'by', header: 'By', cell: ({ getValue }) => <span className="text-xs">{getValue()}</span> },
    ];

    return (
        <AppLayout
            title="Pharmacy stock"
            description={`${store.name} — balances are sums of the append-only ledger; nothing edits stock directly.`}
            breadcrumbs={[{ label: 'Pharmacy' }, { label: 'Stock' }]}
        >
            <div className="mb-4 grid grid-cols-2 gap-4 md:grid-cols-4">
                <StatCard title="Stocked drugs" value={drugs.length} icon={Boxes} />
                <StatCard title="Low stock" value={drugs.filter((d) => d.low).length} icon={TriangleAlert} />
                <StatCard title="Movements logged" value={movements.length} icon={Repeat} />
            </div>

            <Section
                title={`Drugs (${drugs.length})`}
                actions={
                    <div className="flex gap-2">
                        {can('B8.6.edit') && (
                            <Button size="sm" variant="outline" onClick={() => { setAdjustForm(EMPTY_ADJUST); setAdjustOpen(true); }}>
                                <Repeat className="h-4 w-4" /> Adjust / issue
                            </Button>
                        )}
                        {can('B8.6.create') && (
                            <Button size="sm" onClick={() => { setReceiveForm(EMPTY_RECEIVE); setReceiveOpen(true); }}>
                                <PackagePlus className="h-4 w-4" /> Receive stock
                            </Button>
                        )}
                    </div>
                }
            >
                {drugs.length === 0 ? (
                    <p className="text-sm text-muted-foreground">No stock yet — post the first receipt.</p>
                ) : (
                    <DataTable columns={drugColumns} data={drugs} pageSize={15} searchPlaceholder="Search drug…" />
                )}
            </Section>

            <Section title={`Movement ledger (${movements.length})`} className="mt-6"
                actions={(
                    <DateRangePicker className="w-72" value={{ from: filters?.from ?? '', to: filters?.to ?? '' }}
                        onChange={(r) => router.get(url('pharmacy/stock'), {
                            from: r.from || undefined, to: r.to || undefined,
                        }, { preserveState: true, preserveScroll: true })} />
                )}>
                {movements.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {filters?.from || filters?.to ? 'No movements in the picked window.' : 'No movements yet.'}
                    </p>
                ) : (
                    <DataTable columns={movementColumns} data={movements} pageSize={15}
                        searchPlaceholder="Search drug, batch or reason…" />
                )}
            </Section>

            <Dialog open={receiveOpen} onOpenChange={(v) => !v && setReceiveOpen(false)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Receive stock</DialogTitle>
                        <DialogDescription>
                            A batch is found-or-created on (store, drug, batch no) — the receipt posts +qty to the ledger (I-1/I-2).
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <FormField label="Drug" required className="sm:col-span-2">
                            <SearchableSelect value={receiveForm.drug_id} placeholder="— drug —"
                                onChange={(v) => setReceiveForm((f) => ({ ...f, drug_id: v }))}
                                options={drugOptions} />
                        </FormField>
                        <FormField label="Quantity" required>
                            <Input type="number" step="any" min="0" value={receiveForm.quantity}
                                onChange={(e) => setReceiveForm((f) => ({ ...f, quantity: e.target.value }))} />
                        </FormField>
                        <FormField label="Batch no." required>
                            <Input value={receiveForm.batch_no} maxLength={60}
                                onChange={(e) => setReceiveForm((f) => ({ ...f, batch_no: e.target.value }))} />
                        </FormField>
                        <FormField label="Expires">
                            <DatePicker clearable value={receiveForm.expires_at}
                                onChange={(d) => setReceiveForm((f) => ({ ...f, expires_at: d }))} />
                        </FormField>
                        {canCost && (
                            <FormField label="Unit cost" hint="I-8 — B8.6.edit only">
                                <Input type="number" step="any" min="0" value={receiveForm.unit_cost}
                                    onChange={(e) => setReceiveForm((f) => ({ ...f, unit_cost: e.target.value }))} />
                            </FormField>
                        )}
                        <FormField label="Supplier">
                            <SearchableSelect value={receiveForm.supplier_id} placeholder="— optional —"
                                onChange={(v) => setReceiveForm((f) => ({ ...f, supplier_id: v }))}
                                options={supplierOptions.map((s) => ({ value: s.id, label: s.name }))} />
                        </FormField>
                        <FormField label="Bin" hint="A8.21 — put-away location">
                            <SearchableSelect value={receiveForm.bin_id} placeholder="— optional —"
                                onChange={(v) => setReceiveForm((f) => ({ ...f, bin_id: v }))}
                                options={(binOptions ?? []).map((b) => ({ value: b.id, label: `${b.code} — ${b.name}` }))} />
                        </FormField>
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setReceiveOpen(false)}>Cancel</Button>
                        <Button onClick={submitReceive}
                            disabled={!receiveForm.drug_id || !(parseFloat(receiveForm.quantity) > 0) || !receiveForm.batch_no.trim()}>
                            Post receipt
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* A8.20 — per-store min/max override (blank = the drug's
                global reorder level; both blank clears the row). */}
            <Dialog open={levelOpen} onOpenChange={(v) => !v && setLevelOpen(false)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Store levels</DialogTitle>
                        <DialogDescription>
                            Min flags LOW at or below it; max flags OVER above it. Leave both blank to
                            clear the override — the drug’s global reorder level then applies.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <FormField label="Min level">
                            <Input type="number" step="any" min="0" value={levelForm.min_level}
                                onChange={(e) => setLevelForm((f) => ({ ...f, min_level: e.target.value }))} />
                        </FormField>
                        <FormField label="Max level">
                            <Input type="number" step="any" min="0" value={levelForm.max_level}
                                onChange={(e) => setLevelForm((f) => ({ ...f, max_level: e.target.value }))} />
                        </FormField>
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setLevelOpen(false)}>Cancel</Button>
                        <Button onClick={submitLevels}>Save</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={adjustOpen} onOpenChange={(v) => !v && setAdjustOpen(false)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Adjustment / issue</DialogTitle>
                        <DialogDescription>
                            Every non-dispense outward movement needs a master reason (I-5); flagged
                            reasons need a second approver (Z-4).
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <FormField label="Drug" required className="sm:col-span-2">
                            <SearchableSelect value={adjustForm.drug_id} placeholder="— drug —"
                                onChange={(v) => setAdjustForm((f) => ({ ...f, drug_id: v, pharmacy_batch_id: '' }))}
                                options={drugOptions} />
                        </FormField>
                        <FormField label="Type" required>
                            <SearchableSelect value={adjustForm.type}
                                onChange={(v) => setAdjustForm((f) => ({ ...f, type: v }))}
                                options={[
                                    ['issue', 'Issue — stock out (reasoned)'],
                                    ['adjustment', 'Adjustment — counted fix (reasoned)'],
                                ]} />
                        </FormField>
                        {adjustForm.type === 'adjustment' && (
                            <FormField label="Direction" required>
                                <SearchableSelect value={adjustForm.direction}
                                    onChange={(v) => setAdjustForm((f) => ({ ...f, direction: v }))}
                                    options={[['out', 'Out — reduce'], ['in', 'In — found stock']]} />
                            </FormField>
                        )}
                        <FormField label="Batch" hint="Outward moves post against one batch">
                            <SearchableSelect value={adjustForm.pharmacy_batch_id} placeholder="— batch —"
                                onChange={(v) => setAdjustForm((f) => ({ ...f, pharmacy_batch_id: v }))}
                                options={(adjustDrug?.batches ?? []).map((b) => ({
                                    value: b.id,
                                    label: `${b.batch_no} · ${formatNumber(b.qty)}${b.expires_at ? ` · exp ${b.expires_at}` : ''}${b.quarantined ? ' · Q' : ''}`,
                                }))} />
                        </FormField>
                        <FormField label="Quantity" required>
                            <Input type="number" step="any" min="0" value={adjustForm.quantity}
                                onChange={(e) => setAdjustForm((f) => ({ ...f, quantity: e.target.value }))} />
                        </FormField>
                        <FormField label="Reason" required={adjustForm.type === 'adjustment'} className="sm:col-span-2"
                            hint={adjustForm.type === 'issue' ? 'Optional for issues; mandatory on adjustments (I-5)' : undefined}>
                            <SearchableSelect value={adjustForm.adjustment_reason_id} placeholder="— reason —"
                                onChange={(v) => setAdjustForm((f) => ({ ...f, adjustment_reason_id: v }))}
                                options={adjustmentReasons.map((r) => ({
                                    value: r.id,
                                    label: `${r.name}${r.requires_approval ? ' (needs approver)' : ''}`,
                                }))} />
                        </FormField>
                        {adjustReason?.requires_approval && (
                            <FormField label="Approver" required className="sm:col-span-2"
                                hint="Z-4 — a different user must approve this reason">
                                <SearchableSelect value={adjustForm.approver_id} placeholder="— approver —"
                                    onChange={(v) => setAdjustForm((f) => ({ ...f, approver_id: v }))}
                                    options={approverOptions.map((u) => ({ value: u.id, label: u.name }))} />
                            </FormField>
                        )}
                        <FormField label="Note" className="sm:col-span-2">
                            <Input value={adjustForm.note} maxLength={300}
                                onChange={(e) => setAdjustForm((f) => ({ ...f, note: e.target.value }))} />
                        </FormField>
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setAdjustOpen(false)}>Cancel</Button>
                        <Button onClick={submitAdjust}
                            disabled={!adjustForm.drug_id || !(parseFloat(adjustForm.quantity) > 0)
                                || (adjustForm.type === 'adjustment' && !adjustForm.adjustment_reason_id)
                                || (adjustReason?.requires_approval && !adjustForm.approver_id)}>
                            Post movement
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
