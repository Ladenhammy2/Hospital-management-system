import { useMemo, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { ArrowLeft, Plus, Send, Trash2 } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { FormField } from '@/src/components/ui/forms';
import { Alert } from '@/src/components/ui/feedback';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { url } from '@/src/lib/url';

const inputClass = 'h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm';

/** B10.2 — raise or edit a purchase order, optionally converting an
 *  approved requisition. The total is derived by the server (F-10);
 *  the approval gate (Z-4 + Z-5 limit) happens on the order detail.
 *  Editing is drafts-only — the requisition link is immutable and a
 *  requisition-named supplier stays locked. */
export default function OrderForm({ stores, suppliers, drugs, requisitions, order = null }) {
    const editing = !!order;
    const [form, setForm] = useState({
        store_id: order?.store_id ?? stores[0]?.id ?? null,
        supplier_id: order?.supplier_id ?? null,
        purchase_requisition_id: null,
        expected_on: order?.expected_on ?? '',
        note: order?.note ?? '',
    });
    const [lines, setLines] = useState(
        order?.items?.length
            ? order.items.map((i) => ({ drug_id: i.drug_id, quantity: String(i.quantity), unit_price: String(i.unit_price) }))
            : [{ drug_id: null, quantity: '', unit_price: '' }]
    );
    const [errors, setErrors] = useState({});
    const supplierLocked = !!order?.locked_supplier_id;

    const drugOptions = useMemo(() => drugs.map((d) => ({ value: d.id, label: d.label })), [drugs]);
    const costById = useMemo(() => new Map(drugs.map((d) => [d.id, d.cost_price])), [drugs]);
    const storeOptions = useMemo(() => stores.map((s) => ({ value: s.id, label: `${s.code} — ${s.name}` })), [stores]);
    const supplierOptions = useMemo(() => suppliers.map((s) => ({ value: s.id, label: s.name })), [suppliers]);
    const reqOptions = useMemo(() => [
        { value: null, label: 'No requisition (standalone order)' },
        ...requisitions.map((r) => ({ value: r.id, label: r.number })),
    ], [requisitions]);

    const setLine = (i, patch) => setLines((ls) => ls.map((l, k) => (k === i ? { ...l, ...patch } : l)));
    const addLine = () => setLines((ls) => [...ls, { drug_id: null, quantity: '', unit_price: '' }]);
    const dropLine = (i) => setLines((ls) => ls.filter((_, k) => k !== i));

    // Picking a requisition prefills the line grid from its items —
    // and locks the supplier to the one the requisition names.
    const pickRequisition = (id) => {
        const req = requisitions.find((r) => r.id === id);
        setForm((f) => ({ ...f, purchase_requisition_id: id,
            ...(req?.supplier_id ? { supplier_id: req.supplier_id } : {}) }));
        if (req) {
            setLines(req.items.map((i) => ({
                drug_id: i.drug_id,
                quantity: String(i.quantity),
                // The catalogue cost pre-fills the agreed price — still editable.
                unit_price: costById.get(i.drug_id) != null ? String(costById.get(i.drug_id)) : '',
            })));
        }
    };

    // Picking a drug seeds the unit price from its reference cost.
    const pickDrug = (i, v) => {
        const cost = costById.get(v);
        setLine(i, { drug_id: v, ...(cost != null ? { unit_price: String(cost) } : {}) });
    };

    const total = lines.reduce((s, l) => s + (parseFloat(l.quantity) || 0) * (parseFloat(l.unit_price) || 0), 0);
    const valid = form.supplier_id && lines.some((l) => l.drug_id && parseFloat(l.quantity) > 0 && parseFloat(l.unit_price) >= 0);
    // A pending-approval order saves edits in place — submit only
    // offers while it's still a draft.
    const canSubmit = !editing || order.status === 'draft';

    const payload = (submitFlag) => ({
        supplier_id: form.supplier_id,
        expected_on: form.expected_on || null,
        note: form.note || null,
        submit: submitFlag,
        lines: lines.filter((l) => l.drug_id && parseFloat(l.quantity) > 0).map((l) => ({
            drug_id: l.drug_id, quantity: parseFloat(l.quantity), unit_price: parseFloat(l.unit_price) || 0,
        })),
    });

    const submit = (submitFlag) => editing
        ? router.put(url(`procurement/orders/${order.id}`), payload(submitFlag), { onError: setErrors })
        : router.post(url('procurement/orders'), {
            ...payload(submitFlag), store_id: form.store_id,
            purchase_requisition_id: form.purchase_requisition_id,
        }, { onError: setErrors });

    return (
        <AppLayout
            title={editing ? `Edit order ${order.number}` : 'New purchase order'}
            description={editing
                ? 'Editable until approved — the line set rewrites on save and the total re-derives.'
                : 'Commit to a supplier — approval (Z-4/Z-5) then receiving against it.'}
            breadcrumbs={[{ label: 'Inventory' }, { label: 'Purchase orders', href: url('procurement/orders') }, { label: editing ? 'Edit' : 'New' }]}
        >
            <div className="mb-4">
                <Button variant="ghost" size="sm" asChild>
                    <Link href={editing ? url(`procurement/orders/${order.id}`) : url('procurement/orders')}>
                        <ArrowLeft className="h-4 w-4" /> Back
                    </Link>
                </Button>
            </div>

            {stores.length === 0 && (
                <Alert variant="warning" className="mb-4" title="No store assigned"
                    description="You aren't assigned to any store (I-9) — an administrator must grant access." />
            )}
            {errors.lines && <Alert variant="destructive" className="mb-4" title="Check the lines" description={errors.lines} />}
            {errors.supplier_id && <Alert variant="destructive" className="mb-4" title="Supplier" description={errors.supplier_id} />}

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <div className="lg:col-span-2">
                    <Section title="Order lines" description="Quantity and agreed unit price — the total is derived, never typed.">
                        <div className="space-y-2">
                            {lines.map((l, i) => (
                                <div key={i} className="grid grid-cols-12 items-end gap-2">
                                    <div className="col-span-5">
                                        <FormField label={i === 0 ? 'Drug' : ''} required={i === 0}>
                                            <SearchableSelect value={l.drug_id} onChange={(v) => pickDrug(i, v)}
                                                options={drugOptions} placeholder="Select drug…" />
                                        </FormField>
                                    </div>
                                    <div className="col-span-3">
                                        <FormField label={i === 0 ? 'Qty' : ''} required={i === 0}>
                                            <input type="number" min="0" step="any" value={l.quantity}
                                                onChange={(e) => setLine(i, { quantity: e.target.value })} className={inputClass} />
                                        </FormField>
                                    </div>
                                    <div className="col-span-3">
                                        <FormField label={i === 0 ? 'Unit price' : ''} required={i === 0}>
                                            <input type="number" min="0" step="0.01" value={l.unit_price}
                                                onChange={(e) => setLine(i, { unit_price: e.target.value })} className={inputClass} />
                                        </FormField>
                                    </div>
                                    <div className="col-span-1 pb-1">
                                        <Button variant="ghost" size="sm" onClick={() => dropLine(i)} disabled={lines.length === 1}>
                                            <Trash2 className="h-4 w-4" />
                                        </Button>
                                    </div>
                                </div>
                            ))}
                            <Button variant="outline" size="sm" onClick={addLine}>
                                <Plus className="h-4 w-4" /> Add line
                            </Button>
                        </div>
                    </Section>
                </div>

                <div>
                    <Section title="Order details">
                        <div className="space-y-3">
                            <FormField label="Supplier" required
                                hint={supplierLocked ? `Locked — the requisition ${order.requisition_number} named this vendor.` : undefined}>
                                <SearchableSelect value={form.supplier_id} onChange={(v) => setForm({ ...form, supplier_id: v })}
                                    options={supplierOptions} placeholder="Select supplier…" disabled={supplierLocked} />
                            </FormField>
                            {!editing && stores.length > 1 && (
                                <FormField label="Store" required>
                                    <SearchableSelect value={form.store_id} onChange={(v) => setForm({ ...form, store_id: v })}
                                        options={storeOptions} />
                                </FormField>
                            )}
                            {!editing && (
                                <FormField label="From requisition">
                                    <SearchableSelect value={form.purchase_requisition_id} onChange={pickRequisition}
                                        options={reqOptions} />
                                </FormField>
                            )}
                            {editing && order.requisition_number && (
                                <div className="text-xs text-muted-foreground">
                                    Converted from requisition <span className="font-mono">{order.requisition_number}</span>
                                </div>
                            )}
                            <FormField label="Expected on">
                                <input type="date" value={form.expected_on}
                                    onChange={(e) => setForm({ ...form, expected_on: e.target.value })} className={inputClass} />
                            </FormField>
                            <FormField label="Note">
                                <textarea value={form.note} onChange={(e) => setForm({ ...form, note: e.target.value })}
                                    rows={3} className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm" />
                            </FormField>
                            <div className="flex items-center justify-between border-t pt-3">
                                <span className="text-sm text-muted-foreground">Order total (derived)</span>
                                <MoneyDisplay amount={total} className="text-lg font-semibold" />
                            </div>
                        </div>
                    </Section>

                    <div className="mt-4 space-y-2">
                        {canSubmit && (
                            <Button className="w-full" disabled={!valid || stores.length === 0} onClick={() => submit(true)}>
                                <Send className="h-4 w-4" /> {editing ? 'Save & submit for approval' : 'Create & submit for approval'}
                            </Button>
                        )}
                        <Button variant="outline" className="w-full" disabled={!valid || stores.length === 0} onClick={() => submit(false)}>
                            {editing ? 'Save changes' : 'Save as draft'}
                        </Button>
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}
