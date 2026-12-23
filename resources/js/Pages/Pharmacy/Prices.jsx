import { useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { CircleCheck, Pencil, Plus, RotateCcw, Trash2 } from 'lucide-react';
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
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatCurrency, formatDate, formatDateTime } from '@/src/lib/formatters';

const inputClass = 'h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm';
const EMPTY = { drug_id: '', patient_category_id: '', price: '', effective_from: '' };

/** A8.24 — effective-dated drug prices (M-2). New rows land `pending`
 *  and only become chargeable after a *different* user approves them
 *  (M-6/Z-4 — self-approval is refused and audited). Approving
 *  supersedes the older approved row for the same drug+category. */
export default function Prices({ rows, drugOptions, categoryOptions, routes, defaultMargin }) {
    const { can } = usePermissions();
    const { auth, settings } = usePage().props;
    const [dialogOpen, setDialogOpen] = useState(false);
    const [editing, setEditing] = useState(null);
    const [form, setForm] = useState(EMPTY);
    const [suggestion, setSuggestion] = useState(null);

    const decimals = settings?.decimal_precision ?? 2;

    // Suggested price = cost × (1 + margin). The margin resolves
    // category → product → company default; the suggestion only ever
    // fills the field — a hand-typed price is never overwritten.
    const suggest = (drugId, catId) => {
        const drug = drugOptions.find((d) => String(d.value) === String(drugId));
        if (!drug) return null;
        const cost = parseFloat(drug.cost_price);
        if (!isFinite(cost)) return null;
        const cat = categoryOptions.find((c) => String(c.value) === String(catId));
        const margin = cat?.margin_percent ?? drug.margin_percent ?? defaultMargin;
        if (margin === null || margin === undefined || !isFinite(parseFloat(margin))) return null;
        const m = parseFloat(margin);
        return { cost, margin: m, source: cat?.margin_percent != null ? 'category' : (drug.margin_percent != null ? 'product' : 'company default'),
            price: +(cost * (1 + m / 100)).toFixed(decimals) };
    };

    const applyPick = (patch) => setForm((f) => {
        const next = { ...f, ...patch };
        const s = suggest(next.drug_id, next.patient_category_id);
        setSuggestion(s);
        if (s && (f.price === '' || +f.price === suggestion?.price)) {
            next.price = String(s.price);
        }
        return next;
    });

    const openDialog = () => { setEditing(null); setForm(EMPTY); setSuggestion(null); setDialogOpen(true); };
    const openEdit = (r) => {
        setEditing(r);
        setForm({
            drug_id: r.drug_id, patient_category_id: r.patient_category_id ?? '',
            price: String(r.price), effective_from: r.effective_from ?? '',
        });
        setSuggestion(null);
        setDialogOpen(true);
    };
    // Approved/superseded rows are history (D-7) — "revise" pre-fills
    // a NEW pending row that supersedes on approval, never mutates.
    const openRevise = (r) => {
        setEditing(null);
        setForm({
            drug_id: r.drug_id, patient_category_id: r.patient_category_id ?? '',
            price: String(r.price), effective_from: '',
        });
        setSuggestion(suggest(r.drug_id, r.patient_category_id));
        setDialogOpen(true);
    };

    const pending = rows.filter((r) => r.status === 'pending');
    const history = rows.filter((r) => r.status !== 'pending');

    const payload = () => ({ ...form, patient_category_id: form.patient_category_id || null });
    const close = () => { setDialogOpen(false); setEditing(null); setForm(EMPTY); };
    const submit = () => {
        const opts = { preserveScroll: true, onSuccess: close };
        if (editing) {
            router.put(routes.update.replace('__ID__', editing.id), payload(), opts);
        } else {
            router.post(routes.store, payload(), opts);
        }
    };

    const approve = (id) => router.post(routes.approve.replace('__ID__', id), {}, { preserveScroll: true });
    const destroy = (id) => router.delete(routes.destroy.replace('__ID__', id), { preserveScroll: true });

    const columns = [
        { accessorKey: 'drug', header: 'Drug', cell: ({ getValue }) => <span className="font-medium">{getValue()}</span> },
        {
            accessorKey: 'patient_category', header: 'Category',
            cell: ({ getValue }) => getValue()
                ? <Badge variant="outline">{getValue()}</Badge>
                : <span className="text-xs text-muted-foreground">all patients</span>,
        },
        {
            accessorKey: 'price', header: 'Price',
            cell: ({ getValue }) => <span className="font-semibold">{formatCurrency(getValue())}</span>,
        },
        {
            accessorKey: 'effective_from', header: 'Effective',
            cell: ({ getValue }) => <span className="text-sm">{formatDate(getValue())}</span>,
        },
        {
            accessorKey: 'status', header: 'Status',
            cell: ({ getValue }) => (
                <Badge variant={{ pending: 'warning', approved: 'success', superseded: 'outline' }[getValue()] ?? 'outline'}>
                    {getValue().toUpperCase()}
                </Badge>
            ),
        },
        {
            accessorKey: 'created_by', header: 'By',
            cell: ({ row }) => (
                <div className="flex flex-col text-xs">
                    <span>{row.original.created_by}</span>
                    {row.original.approved_by && (
                        <span className="text-muted-foreground">✓ {row.original.approved_by}</span>
                    )}
                </div>
            ),
        },
        {
            id: 'actions', header: '',
            cell: ({ row }) => {
                const r = row.original;
                return (
                    <div className="flex justify-end gap-1">
                        {r.status === 'pending' && can('A8.24.edit') && (
                            <Button size="sm" variant="outline" onClick={() => openEdit(r)} title="Edit this pending row">
                                <Pencil className="h-4 w-4" />
                            </Button>
                        )}
                        {r.status === 'pending' && can('A8.24.approve') && (
                            <Button size="sm" variant="outline" onClick={() => approve(r.id)}
                                title={r.created_by_id === auth.user.id && !can('A8.24S.approve') ? 'You created this row — another user must approve (Z-4)' : 'Approve price'}>
                                <CircleCheck className="h-4 w-4" /> Approve
                            </Button>
                        )}
                        {r.status === 'pending' && can('A8.24.void') && (
                            <Button size="sm" variant="outline" onClick={() => destroy(r.id)} title="Remove this pending row">
                                <Trash2 className="h-4 w-4" />
                            </Button>
                        )}
                        {r.status !== 'pending' && can('A8.24.create') && (
                            <Button size="sm" variant="outline" onClick={() => openRevise(r)}
                                title="Post a new pending price that supersedes this row on approval">
                                <RotateCcw className="h-4 w-4" /> Revise
                            </Button>
                        )}
                    </div>
                );
            },
        },
    ];

    return (
        <AppLayout
            title="Drug prices"
            description="Effective-dated price lists — a new price only becomes chargeable after a second user approves it."
            breadcrumbs={[{ label: 'Pharmacy' }, { label: 'Prices' }]}
            actions={can('A8.24.create') && (
                <Button size="sm" onClick={openDialog}>
                    <Plus className="h-4 w-4" /> New price
                </Button>
            )}
        >
            <div className="mb-4 grid grid-cols-2 gap-4 md:grid-cols-4">
                <StatCard title="Pending approval" value={pending.length} icon={CircleCheck} />
                <StatCard title="Approved" value={history.filter((r) => r.status === 'approved').length} icon={CircleCheck} />
            </div>

            <Section title={`Awaiting approval (${pending.length})`}
                description="Pending rows never resolve for charges — approve or remove them.">
                {pending.length === 0 ? (
                    <p className="text-sm text-muted-foreground">Nothing pending.</p>
                ) : (
                    <DataTable columns={columns} data={pending} pageSize={10} searchPlaceholder="Search drug…" />
                )}
            </Section>

            <Section title={`Price history (${history.length})`} className="mt-6">
                {history.length === 0 ? (
                    <p className="text-sm text-muted-foreground">No approved prices yet.</p>
                ) : (
                    <DataTable columns={columns} data={history} pageSize={15} searchPlaceholder="Search drug…" />
                )}
            </Section>

            <Dialog open={dialogOpen} onOpenChange={(v) => !v && close()}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{editing ? `Edit pending price — ${editing.drug}` : 'New drug price'}</DialogTitle>
                        <DialogDescription>
                            {editing
                                ? 'Corrects the pending row — the edited values still need a second user to approve before they charge.'
                                : 'Saves as pending — a different user must approve it before it charges (M-6/Z-4).'}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <FormField label="Drug" required className="sm:col-span-2">
                            <SearchableSelect value={form.drug_id} placeholder="— drug —"
                                onChange={(v) => applyPick({ drug_id: v })}
                                options={drugOptions} />
                        </FormField>
                        <FormField label="Patient category" hint="Blank = default price for all patients">
                            <SearchableSelect value={form.patient_category_id} placeholder="— all —"
                                onChange={(v) => applyPick({ patient_category_id: v })}
                                options={categoryOptions} />
                        </FormField>
                        <FormField label="Effective from" required>
                            <input type="date" value={form.effective_from} className={inputClass}
                                onChange={(e) => setForm((f) => ({ ...f, effective_from: e.target.value }))} />
                        </FormField>
                        <FormField label="Price" required className="sm:col-span-2"
                            hint={suggestion
                                ? `cost ${formatCurrency(suggestion.cost)} · ${suggestion.margin}% ${suggestion.source} margin → suggested ${formatCurrency(suggestion.price)}`
                                : undefined}>
                            <input type="number" step="any" min="0" value={form.price} className={inputClass}
                                onChange={(e) => setForm((f) => ({ ...f, price: e.target.value }))} />
                        </FormField>
                        {suggestion && (
                            <div className="-mt-2 sm:col-span-2">
                                <button type="button"
                                    onClick={() => setForm((f) => ({ ...f, price: String(suggestion.price) }))}
                                    className="text-xs font-medium text-[#0d6b58] hover:underline">
                                    Use suggested {formatCurrency(suggestion.price)} (cost {formatCurrency(suggestion.cost)} + {suggestion.margin}%)
                                </button>
                            </div>
                        )}
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={close}>Cancel</Button>
                        <Button onClick={submit}
                            disabled={!form.drug_id || !(parseFloat(form.price) >= 0) || !form.effective_from}>
                            {editing ? 'Save changes' : 'Save pending'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
