import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { ArrowLeft, PackagePlus, Trash2 } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { FormField } from '@/src/components/ui/forms';
import { Input } from '@/src/components/ui/inputs';
import { usePermissions } from '@/src/hooks/use-permissions';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

/** B4.10 — the kit editor: one procedure's expected consumables.
 *  `default_qty` prefills the complete dialog; `required` lines warn
 *  when confirmed with zero usage (they never block — the room's
 *  actuals rule). */
export default function Kit({ procedure, kit = [], consumableOptions = [] }) {
    const { can } = usePermissions();
    const [form, setForm] = useState({ drug_id: '', default_qty: '1', unit_label: '', required: false, billable: true });
    const [editing, setEditing] = useState(null); // kit id → draft values

    const add = () => router.post(
        url(`procedure-room/kits/${procedure.id}/items`),
        { ...form, default_qty: Number(form.default_qty) || 0 },
        { preserveScroll: true, onSuccess: () => setForm({ drug_id: '', default_qty: '1', unit_label: '', required: false, billable: true }) });

    const save = (line) => router.put(
        url(`procedure-room/kits/items/${line.id}`),
        { default_qty: Number(editing?.default_qty) || line.default_qty,
          unit_label: editing?.unit_label ?? line.unit,
          required: editing?.required ?? line.required,
          billable: editing?.billable ?? line.billable },
        { preserveScroll: true, onSuccess: () => setEditing(null) });

    const remove = (line) => router.delete(
        url(`procedure-room/kits/items/${line.id}`),
        { preserveScroll: true });

    const columns = [
        {
            accessorKey: 'drug', header: 'Consumable',
            cell: ({ row }) => <span className="font-medium">{row.original.drug}</span>,
        },
        {
            accessorKey: 'default_qty', header: 'Default qty',
            cell: ({ row }) => {
                const l = row.original;
                return editing?.id === l.id ? (
                    <input type="number" min="0.001" step="any"
                        value={editing.default_qty}
                        onChange={(e) => setEditing({ ...editing, default_qty: e.target.value })}
                        className="h-7 w-20 rounded-md border border-input bg-white px-1.5 text-right text-sm shadow-sm" />
                ) : <span className="tabular-nums">{l.default_qty}</span>;
            },
        },
        {
            accessorKey: 'unit', header: 'Unit',
            cell: ({ row }) => {
                const l = row.original;
                return editing?.id === l.id ? (
                    <input value={editing.unit_label} maxLength={20}
                        onChange={(e) => setEditing({ ...editing, unit_label: e.target.value })}
                        className="h-7 w-20 rounded-md border border-input bg-white px-1.5 text-sm shadow-sm" />
                ) : <span className="text-muted-foreground">{l.unit ?? '—'}</span>;
            },
        },
        {
            accessorKey: 'required', header: 'Kit-required',
            cell: ({ row }) => {
                const l = row.original;
                return editing?.id === l.id ? (
                    <input type="checkbox" checked={!!editing.required}
                        onChange={(e) => setEditing({ ...editing, required: e.target.checked })}
                        className="h-4 w-4 rounded border-input" />
                ) : l.required ? <Badge variant="warning" className="text-[10px]">required</Badge>
                    : <span className="text-xs text-muted-foreground">optional</span>;
            },
        },
        {
            accessorKey: 'billable', header: 'Bills with procedure',
            cell: ({ row }) => {
                const l = row.original;
                return editing?.id === l.id ? (
                    <input type="checkbox" checked={!!editing.billable}
                        onChange={(e) => setEditing({ ...editing, billable: e.target.checked })}
                        className="h-4 w-4 rounded border-input" />
                ) : l.billable ? <Badge variant="secondary" className="text-[10px]">billable</Badge>
                    : <span className="text-xs text-muted-foreground">absorbed</span>;
            },
        },
        {
            id: 'actions', header: '',
            cell: ({ row }) => {
                const l = row.original;
                if (!can('B4.10.edit')) return null;
                return (
                    <div className="flex justify-end gap-1.5">
                        {editing?.id === l.id ? (
                            <>
                                <Button size="sm" className="h-7 text-xs" onClick={() => save(l)}>Save</Button>
                                <Button size="sm" variant="outline" className="h-7 text-xs" onClick={() => setEditing(null)}>Cancel</Button>
                            </>
                        ) : (
                            <Button size="sm" variant="outline" className="h-7 text-xs"
                                onClick={() => setEditing({ id: l.id, default_qty: l.default_qty, unit_label: l.unit ?? '', required: l.required, billable: l.billable })}>
                                Edit
                            </Button>
                        )}
                        {can('B4.10.void') && (
                            <Button size="sm" variant="ghost" className="h-7 px-2 text-red-600" onClick={() => remove(l)}>
                                <Trash2 className="h-3.5 w-3.5" />
                            </Button>
                        )}
                    </div>
                );
            },
        },
    ];

    return (
        <AppLayout
            title={`Kit — ${procedure.name}`}
            description={`${procedure.category?.replace('_', ' ') ?? ''} · the materials this procedure expects to consume.`}
            breadcrumbs={[
                { label: 'Procedures' },
                { label: 'Consumable kits', href: url('procedure-room/kits') },
                { label: procedure.name },
            ]}
        >
            <div className="mb-4 flex items-center justify-between">
                <span className="text-sm text-muted-foreground">
                    {kit.length} line{kit.length === 1 ? '' : 's'} — the complete dialog prefills from this map.
                </span>
                <Button variant="outline" size="sm" asChild>
                    <Link href={url('procedure-room/kits')}><ArrowLeft className="h-4 w-4" /> All kits</Link>
                </Button>
            </div>

            {can('B4.10.create') && (
                <Section title="Add consumable" className="mb-4">
                    <div className="flex flex-wrap items-end gap-3">
                        <FormField label="Consumable" className="min-w-56 flex-1">
                            <SearchableSelect
                                value={form.drug_id === '' ? '' : String(form.drug_id)}
                                onChange={(v) => setForm({ ...form, drug_id: v })}
                                placeholder="Pick a consumable drug…"
                                options={consumableOptions}
                            />
                        </FormField>
                        <FormField label="Default qty">
                            <Input type="number" min="0.001" step="any" className="h-9 w-24 text-right"
                                value={form.default_qty}
                                onChange={(e) => setForm({ ...form, default_qty: e.target.value })} />
                        </FormField>
                        <FormField label="Unit">
                            <Input className="h-9 w-24" maxLength={20} placeholder="piece / sachet"
                                value={form.unit_label}
                                onChange={(e) => setForm({ ...form, unit_label: e.target.value })} />
                        </FormField>
                        <label className={cn('mb-2 flex items-center gap-1.5 text-xs text-muted-foreground')}>
                            <input type="checkbox" checked={form.required}
                                onChange={(e) => setForm({ ...form, required: e.target.checked })}
                                className="h-3.5 w-3.5 rounded border-input" />
                            kit-required
                        </label>
                        <label className={cn('mb-2 flex items-center gap-1.5 text-xs text-muted-foreground')}
                            title="Billable lines invoice with the procedure (the package); off = absorbed in the procedure price — stock still deducts">
                            <input type="checkbox" checked={form.billable}
                                onChange={(e) => setForm({ ...form, billable: e.target.checked })}
                                className="h-3.5 w-3.5 rounded border-input" />
                            billable
                        </label>
                        <Button className="mb-0.5" onClick={add}
                            disabled={!form.drug_id || !(Number(form.default_qty) > 0)}>
                            <PackagePlus className="h-4 w-4" /> Add line
                        </Button>
                    </div>
                </Section>
            )}

            <Section title={`Kit lines (${kit.length})`}>
                {kit.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        No consumables mapped — the room completes this procedure without a prefilled kit.
                    </p>
                ) : (
                    <DataTable columns={columns} data={kit} pageSize={12} />
                )}
            </Section>
        </AppLayout>
    );
}
