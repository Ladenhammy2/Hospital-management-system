import { useState } from 'react';
import { router } from '@inertiajs/react';
import {
    Boxes,
    Pencil,
    Plus,
    Repeat,
    TriangleAlert,
} from 'lucide-react';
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
import { DateRangePicker } from '@/src/components/ui/inputs';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDate, formatNumber } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

const inputClass = 'h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm';
const EMPTY_REAGENT = { code: '', name: '', unit_of_measure_id: '', reorder_level: '' };
const EMPTY_MOVE = { lab_reagent_id: '', type: 'receipt', direction: 'in', quantity: '', batch_no: '', expires_at: '', reason: '' };


/** B6.12 — the reagent ledger. Balances are sums of movements
 *  (I-1): receipts add stock (batch+expiry, I-2), usage draws FEFO
 *  and can never oversell (I-3), adjustments carry a mandatory reason
 *  (I-5). Low rows flag against reorder_level. */
export default function Stock({ reagents, movements, unitOptions, stats, filters }) {
        const { can } = usePermissions();



    const [reagentDialog, setReagentDialog] = useState(null); // {mode:'new'|'edit', row?}
    const [reagentForm, setReagentForm] = useState(EMPTY_REAGENT);
    const [moveOpen, setMoveOpen] = useState(false);
    const [moveForm, setMoveForm] = useState(EMPTY_MOVE);

    // The range scopes the movement ledger only — the reagent list is
    // current state, not a dated list.
    const apply = (over = {}) => router.get(url('laboratory/stock'), {
        from: 'from' in over ? (over.from || undefined) : (filters?.from || undefined),
        to: 'to' in over ? (over.to || undefined) : (filters?.to || undefined),
    }, { preserveState: true, preserveScroll: true });

    const ranged = Boolean(filters?.from || filters?.to);
    const rangeLabel = filters?.from === filters?.to
        ? formatDate(filters?.from)
        : `${formatDate(filters?.from)} → ${formatDate(filters?.to)}`;

    const openReagent = (row) => {
        setReagentForm(row ? {
            name: row.name,
            unit_of_measure_id: reagents.find((r) => r.id === row.id)?.unit_of_measure_id ?? '',
            reorder_level: row.reorder_level ?? '',
            active: row.active,
        } : EMPTY_REAGENT);
        setReagentDialog({ mode: row ? 'edit' : 'new', row });
    };

    const submitReagent = () => {
        if (reagentDialog.mode === 'new') {
            router.post(url('laboratory/stock/reagents'), {
                ...reagentForm,
                unit_of_measure_id: reagentForm.unit_of_measure_id || null,
                reorder_level: reagentForm.reorder_level !== '' ? reagentForm.reorder_level : null,
            }, { preserveScroll: true, onSuccess: () => setReagentDialog(null) });
        } else {
            router.put(url(`laboratory/stock/reagents/${reagentDialog.row.id}`), {
                ...reagentForm,
                unit_of_measure_id: reagentForm.unit_of_measure_id || null,
                reorder_level: reagentForm.reorder_level !== '' ? reagentForm.reorder_level : null,
            }, { preserveScroll: true, onSuccess: () => setReagentDialog(null) });
        }
    };

    const submitMove = () => router.post(url('laboratory/stock/movements'), {
        ...moveForm,
        batch_no: moveForm.batch_no || null,
        expires_at: moveForm.expires_at || null,
        reason: moveForm.reason || null,
    }, { preserveScroll: true, onSuccess: () => { setMoveOpen(false); setMoveForm(EMPTY_MOVE); } });

    const reagentColumns = [
        {
            accessorKey: 'name',
            header: 'Reagent',
            cell: ({ row }) => (
                <div className="flex flex-col">
                    <span className="font-medium">
                        {row.original.name}
                        {!row.original.active && (
                            <Badge variant="outline" className="ml-1 text-[10px] text-muted-foreground">inactive</Badge>
                        )}
                    </span>
                    <span className="font-mono text-xs text-muted-foreground">{row.original.code}</span>
                </div>
            ),
        },
        {
            accessorKey: 'balance',
            header: 'On hand',
            cell: ({ row }) => (
                <span className={cn('font-semibold', row.original.low && 'text-red-700')}>
                    {formatNumber(row.original.balance)}{row.original.unit ? ` ${row.original.unit}` : ''}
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
            cell: ({ getValue }) => getValue() ? (
                <Badge variant="destructive"><TriangleAlert className="mr-1 h-3 w-3" />LOW</Badge>
            ) : (
                <Badge variant="success">OK</Badge>
            ),
        },
        {
            accessorKey: 'batches',
            header: 'Batches (FEFO order)',
            cell: ({ getValue }) => {
                const batches = getValue();
                if (!batches.length) return <span className="text-xs text-muted-foreground">—</span>;
                return (
                    <div className="flex flex-wrap gap-1">
                        {batches.map((b) => (
                            <Badge key={b.batch_no}
                                variant={b.expired ? 'destructive' : b.expiring ? 'warning' : 'outline'}
                                className="text-[10px]">
                                {b.batch_no} · {formatNumber(b.qty)}
                                {b.expires_at ? ` · exp ${b.expires_at}` : ''}
                            </Badge>
                        ))}
                    </div>
                );
            },
        },
        {
            id: 'actions',
            header: '',
            cell: ({ row }) => can('B6.12.edit') && (
                <div className="flex justify-end">
                    <Button size="sm" variant="outline" onClick={() => openReagent(row.original)}>
                        <Pencil className="h-4 w-4" /> Edit
                    </Button>
                </div>
            ),
        },
    ];

    const movementColumns = [
        {
            accessorKey: 'at',
            header: 'At',
            cell: ({ getValue }) => <span className="text-xs text-muted-foreground">{getValue()}</span>,
        },
        {
            accessorKey: 'reagent',
            header: 'Reagent',
            cell: ({ getValue }) => <span className="font-medium">{getValue()}</span>,
        },
        {
            accessorKey: 'type',
            header: 'Type',
            cell: ({ getValue }) => {
                const v = { receipt: 'success', usage: 'warning', adjustment: 'outline' }[getValue()] ?? 'outline';
                return <Badge variant={v}>{getValue().toUpperCase()}</Badge>;
            },
        },
        {
            accessorKey: 'quantity',
            header: 'Qty',
            cell: ({ row }) => (
                <span className={cn('font-mono text-sm font-medium',
                    row.original.quantity > 0 ? 'text-emerald-700' : 'text-red-700')}>
                    {row.original.quantity > 0 ? '+' : ''}{formatNumber(row.original.quantity)}
                    {row.original.unit ? ` ${row.original.unit}` : ''}
                </span>
            ),
        },
        {
            accessorKey: 'batch_no',
            header: 'Batch',
            cell: ({ row }) => (
                <span className="font-mono text-xs">
                    {row.original.batch_no ?? '—'}
                    {row.original.expires_at ? ` · exp ${row.original.expires_at}` : ''}
                </span>
            ),
        },
        {
            accessorKey: 'reason',
            header: 'Reason',
            cell: ({ getValue }) => (
                <span className="block max-w-[260px] truncate text-xs text-muted-foreground">{getValue() ?? '—'}</span>
            ),
        },
        {
            accessorKey: 'by',
            header: 'By',
            cell: ({ getValue }) => <span className="text-xs">{getValue()}</span>,
        },
    ];

    return (
        <AppLayout
            title="Lab stock"
            description="Reagents and consumables — every balance is the sum of its ledger movements."
            breadcrumbs={[{ label: 'Laboratory' }, { label: 'Stock' }]}
        >



            <div className="mb-4 grid grid-cols-2 gap-4 md:grid-cols-4">
                <StatCard title="Reagents" value={stats.reagents} icon={Boxes} />
                <StatCard title="Low stock" value={stats.low} icon={TriangleAlert} />
                <StatCard title="Movements today" value={stats.moves_today} icon={Repeat} />
            </div>

            <Section
                title={
                    <div className="flex items-center justify-between">
                        <span>Reagents ({reagents.length})</span>
                        <div className="flex gap-2">
                            {can('B6.12.create') && (
                                <>
                                    <Button size="sm" variant="outline"
                                        onClick={() => { setMoveForm(EMPTY_MOVE); setMoveOpen(true); }}>
                                        <Repeat className="h-4 w-4" /> Post movement
                                    </Button>
                                    <Button size="sm" onClick={() => openReagent(null)}>
                                        <Plus className="h-4 w-4" /> New reagent
                                    </Button>
                                </>
                            )}
                        </div>
                    </div>
                }
            >
                {reagents.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        No reagents yet — add the first one, then post a receipt to stock it.
                    </p>
                ) : (
                    <DataTable columns={reagentColumns} data={reagents} pageSize={15}
                        searchPlaceholder="Search reagent or code…" />
                )}
            </Section>

            <Section title={`Movement ledger${ranged ? ` — ${rangeLabel}` : ''} (${movements.length})`} className="mt-6"
                actions={(
                    <DateRangePicker className="w-72"
                        value={{ from: filters?.from ?? '', to: filters?.to ?? '' }}
                        onChange={(r) => apply({ from: r.from, to: r.to })} />
                )}>
                {movements.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {ranged ? 'No movements in this window.' : 'No movements yet.'}
                    </p>
                ) : (
                    <DataTable columns={movementColumns} data={movements} pageSize={15}
                        searchPlaceholder="Search reagent, batch or reason…" />
                )}
            </Section>

            <Dialog open={!!reagentDialog} onOpenChange={(v) => !v && setReagentDialog(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            {reagentDialog?.mode === 'edit' ? `Edit ${reagentDialog.row.name}` : 'New reagent'}
                        </DialogTitle>
                        <DialogDescription>
                            {reagentDialog?.mode === 'edit'
                                ? 'Renames and reorder levels update live; the ledger is untouched.'
                                : 'The list entry only — post a receipt movement to stock it.'}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-4 sm:grid-cols-2">
                        {reagentDialog?.mode === 'new' && (
                            <FormField label="Code" required hint="Short unique code">
                                <input value={reagentForm.code} maxLength={30} className={inputClass}
                                    onChange={(e) => setReagentForm((f) => ({ ...f, code: e.target.value }))} />
                            </FormField>
                        )}
                        <FormField label="Name" required className={reagentDialog?.mode === 'new' ? '' : 'sm:col-span-2'}>
                            <input value={reagentForm.name} maxLength={120} className={inputClass}
                                onChange={(e) => setReagentForm((f) => ({ ...f, name: e.target.value }))} />
                        </FormField>
                        <FormField label="Unit" hint="What a quantity of one means">
                            <SearchableSelect value={reagentForm.unit_of_measure_id}
                                placeholder="— none —"
                                onChange={(v) => setReagentForm((f) => ({ ...f, unit_of_measure_id: v }))}
                                options={unitOptions} />
                        </FormField>
                        <FormField label="Reorder level" hint="Balance at/below this flags LOW">
                            <input type="number" step="any" min="0" value={reagentForm.reorder_level} className={inputClass}
                                onChange={(e) => setReagentForm((f) => ({ ...f, reorder_level: e.target.value }))} />
                        </FormField>
                        {reagentDialog?.mode === 'edit' && (
                            <FormField label="Active" hint="Inactive reagents can't take movements">
                                <label className="flex h-9 items-center gap-2 text-sm">
                                    <input type="checkbox" checked={!!reagentForm.active}
                                        onChange={(e) => setReagentForm((f) => ({ ...f, active: e.target.checked }))} />
                                    Active
                                </label>
                            </FormField>
                        )}
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setReagentDialog(null)}>Cancel</Button>
                        <Button onClick={submitReagent}
                            disabled={!reagentForm.name.trim() || (reagentDialog?.mode === 'new' && !reagentForm.code.trim())}>
                            {reagentDialog?.mode === 'edit' ? 'Save' : 'Add reagent'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={moveOpen} onOpenChange={(v) => !v && setMoveOpen(false)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Post a movement</DialogTitle>
                        <DialogDescription>
                            Receipt adds stock (batch + expiry ride along); usage draws
                            first-expiry-first-out and can't oversell; adjustments need a reason.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <FormField label="Reagent" required className="sm:col-span-2">
                            <SearchableSelect value={moveForm.lab_reagent_id}
                                placeholder="— choose —"
                                onChange={(v) => setMoveForm((f) => ({ ...f, lab_reagent_id: v }))}
                                options={reagents.filter((r) => r.active).map((r) => ({
                                    value: r.id,
                                    label: `${r.name} — ${formatNumber(r.balance)}${r.unit ? ` ${r.unit}` : ''} on hand`,
                                }))} />
                        </FormField>
                        <FormField label="Type" required>
                            <SearchableSelect value={moveForm.type}
                                onChange={(v) => setMoveForm((f) => ({ ...f, type: v }))}
                                options={[
                                    ['receipt', 'Receipt — stock in'],
                                    ['usage', 'Usage — stock out (FEFO)'],
                                    ['adjustment', 'Adjustment — counted fix'],
                                ]} />
                        </FormField>
                        <FormField label="Quantity" required>
                            <input type="number" step="any" min="0" value={moveForm.quantity} className={inputClass}
                                onChange={(e) => setMoveForm((f) => ({ ...f, quantity: e.target.value }))} />
                        </FormField>
                        {moveForm.type === 'adjustment' && (
                            <FormField label="Direction" required>
                                <SearchableSelect value={moveForm.direction}
                                    onChange={(v) => setMoveForm((f) => ({ ...f, direction: v }))}
                                    options={[['in', 'In — found stock'], ['out', 'Out — write off']]} />
                            </FormField>
                        )}
                        <FormField label="Batch no."
                            hint={moveForm.type === 'usage' ? 'Blank → earliest-expiry batch drawn' : 'Lot reference'}>
                            <input value={moveForm.batch_no} maxLength={60} className={inputClass}
                                onChange={(e) => setMoveForm((f) => ({ ...f, batch_no: e.target.value }))} />
                        </FormField>
                        {moveForm.type === 'receipt' && (
                            <FormField label="Expires" hint="Batch expiry date">
                                <input type="date" value={moveForm.expires_at} className={inputClass}
                                    onChange={(e) => setMoveForm((f) => ({ ...f, expires_at: e.target.value }))} />
                            </FormField>
                        )}
                        <FormField label={moveForm.type === 'receipt' ? 'Reason' : 'Reason (required)'}
                            required={moveForm.type !== 'receipt'} className="sm:col-span-2"
                            hint={moveForm.type === 'receipt' ? 'Optional — e.g. PO number' : 'Why stock is leaving or changing (I-5)'}>
                            <input value={moveForm.reason} maxLength={300} className={inputClass}
                                onChange={(e) => setMoveForm((f) => ({ ...f, reason: e.target.value }))} />
                        </FormField>
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setMoveOpen(false)}>Cancel</Button>
                        <Button onClick={submitMove}
                            disabled={!moveForm.lab_reagent_id || !(parseFloat(moveForm.quantity) > 0)
                                || (moveForm.type !== 'receipt' && !moveForm.reason.trim())}>
                            Post movement
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
