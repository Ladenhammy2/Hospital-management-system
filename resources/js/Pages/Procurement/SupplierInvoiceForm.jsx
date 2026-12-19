import { useMemo, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { ArrowLeft, FileCheck, Plus, Trash2 } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { FormField } from '@/src/components/ui/forms';
import { Alert } from '@/src/components/ui/feedback';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { formatNumber } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const inputClass = 'h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm';

/** B10.4 — enter or edit the supplier's invoice. Picking a PO
 *  pre-fills lines linked to its items so the server runs the I-7
 *  three-way match; unlinked lines flag 'unmatched' (billing what
 *  wasn't ordered is a visible variance, not silent acceptance).
 *  Editing is unpaid-invoices-only — saving re-runs the match. */
export default function SupplierInvoiceForm({ suppliers, drugs, orders, invoice = null }) {
    const editing = !!invoice;
    const [form, setForm] = useState({
        supplier_id: invoice?.supplier_id ?? null,
        purchase_order_id: invoice?.purchase_order_id ?? null,
        invoice_no: invoice?.invoice_no ?? '',
        invoice_date: invoice?.invoice_date ?? '',
    });
    const [items, setItems] = useState(
        invoice?.items?.length
            ? invoice.items.map((i) => ({
                purchase_order_item_id: i.purchase_order_item_id, drug_id: i.drug_id,
                quantity: String(i.quantity), unit_price: String(i.unit_price),
            }))
            : [{ purchase_order_item_id: null, drug_id: null, quantity: '', unit_price: '' }]
    );
    const [errors, setErrors] = useState({});

    const supplierOptions = useMemo(() => suppliers.map((s) => ({ value: s.id, label: s.name })), [suppliers]);
    const drugOptions = useMemo(() => drugs.map((d) => ({ value: d.id, label: d.label })), [drugs]);
    const costById = useMemo(() => new Map(drugs.map((d) => [d.id, d.cost_price])), [drugs]);
    const poOptions = useMemo(() => [
        { value: null, label: 'No PO (free invoice)' },
        ...orders
            .filter((o) => !form.supplier_id || o.supplier_id === form.supplier_id)
            .map((o) => ({ value: o.id, label: o.number })),
    ], [orders, form.supplier_id]);

    const selectedPo = orders.find((o) => o.id === form.purchase_order_id);

    const pickPo = (id) => {
        setForm((f) => ({ ...f, purchase_order_id: id }));
        const po = orders.find((o) => o.id === id);
        if (po) {
            // Prefill from what the GRNs actually accepted — the honest base.
            setItems(po.items.map((i) => ({
                purchase_order_item_id: i.id, drug_id: i.drug_id,
                quantity: String(i.received), unit_price: String(i.unit_price),
                hint: `${i.drug} — received ${formatNumber(i.received)} of ${formatNumber(i.quantity)}`,
            })));
        }
    };

    const setItem = (i, patch) => setItems((ls) => ls.map((l, k) => (k === i ? { ...l, ...patch } : l)));
    const addItem = () => setItems((ls) => [...ls, { purchase_order_item_id: null, drug_id: null, quantity: '', unit_price: '' }]);
    const dropItem = (i) => setItems((ls) => ls.filter((_, k) => k !== i));

    const total = items.reduce((s, l) => s + (parseFloat(l.quantity) || 0) * (parseFloat(l.unit_price) || 0), 0);
    const valid = form.supplier_id && form.invoice_no.trim() && form.invoice_date
        && items.some((l) => l.drug_id && parseFloat(l.quantity) > 0 && parseFloat(l.unit_price) >= 0);

    const payload = () => ({
        supplier_id: form.supplier_id,
        purchase_order_id: form.purchase_order_id,
        invoice_no: form.invoice_no.trim(),
        invoice_date: form.invoice_date,
        items: items.filter((l) => l.drug_id && parseFloat(l.quantity) > 0).map((l) => ({
            purchase_order_item_id: l.purchase_order_item_id,
            drug_id: l.drug_id,
            quantity: parseFloat(l.quantity),
            unit_price: parseFloat(l.unit_price) || 0,
        })),
    });

    const submit = () => editing
        ? router.put(url(`procurement/invoices/${invoice.id}`), payload(), { onError: setErrors })
        : router.post(url('procurement/invoices'), payload(), { onError: setErrors });

    return (
        <AppLayout
            title={editing ? `Edit invoice ${invoice.number}` : 'Enter supplier invoice'}
            description={editing
                ? 'Unpaid only — saving re-runs the three-way match and clears any prior variance sign-off.'
                : 'The bill arrives — lines link to PO items so the three-way match can run (I-7).'}
            breadcrumbs={[{ label: 'Inventory' }, { label: 'Supplier invoices', href: url('procurement/invoices') }, { label: editing ? 'Edit' : 'New' }]}
        >
            <div className="mb-4">
                <Button variant="ghost" size="sm" asChild>
                    <Link href={editing ? url(`procurement/invoices/${invoice.id}`) : url('procurement/invoices')}>
                        <ArrowLeft className="h-4 w-4" /> Back
                    </Link>
                </Button>
            </div>

            {errors.items && <Alert variant="destructive" className="mb-4" title="Check the lines" description={errors.items} />}
            {errors.invoice_no && <Alert variant="destructive" className="mb-4" title="Invoice number" description={errors.invoice_no} />}

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <div className="lg:col-span-2">
                    <Section title="Invoice lines"
                        description="Linked lines match against what GRNs actually received; unlinked lines flag as unmatched.">
                        <div className="space-y-2">
                            {items.map((l, i) => (
                                <div key={i}>
                                    <div className="grid grid-cols-12 items-end gap-2">
                                        <div className="col-span-5">
                                            <FormField label={i === 0 ? 'Drug' : ''} required={i === 0}>
                                                <SearchableSelect value={l.drug_id} onChange={(v) => setItem(i, { drug_id: v, purchase_order_item_id: l.purchase_order_item_id && (selectedPo?.items.find((p) => p.id === l.purchase_order_item_id)?.drug_id === v ? l.purchase_order_item_id : null), ...(costById.get(v) != null ? { unit_price: String(costById.get(v)) } : {}) })}
                                                    options={drugOptions} placeholder="Select drug…" />
                                            </FormField>
                                        </div>
                                        <div className="col-span-3">
                                            <FormField label={i === 0 ? 'Qty invoiced' : ''} required={i === 0}>
                                                <input type="number" min="0" step="any" value={l.quantity}
                                                    onChange={(e) => setItem(i, { quantity: e.target.value })} className={inputClass} />
                                            </FormField>
                                        </div>
                                        <div className="col-span-3">
                                            <FormField label={i === 0 ? 'Unit price' : ''} required={i === 0}>
                                                <input type="number" min="0" step="0.01" value={l.unit_price}
                                                    onChange={(e) => setItem(i, { unit_price: e.target.value })} className={inputClass} />
                                            </FormField>
                                        </div>
                                        <div className="col-span-1 pb-1">
                                            <Button variant="ghost" size="sm" onClick={() => dropItem(i)} disabled={items.length === 1}>
                                                <Trash2 className="h-4 w-4" />
                                            </Button>
                                        </div>
                                    </div>
                                    {l.purchase_order_item_id && l.hint && (
                                        <div className="col-span-11 text-xs text-muted-foreground">linked: {l.hint}</div>
                                    )}
                                </div>
                            ))}
                            <Button variant="outline" size="sm" onClick={addItem}>
                                <Plus className="h-4 w-4" /> Add line
                            </Button>
                        </div>
                    </Section>
                </div>

                <div>
                    <Section title="Invoice details">
                        <div className="space-y-3">
                            <FormField label="Supplier" required>
                                <SearchableSelect value={form.supplier_id}
                                    onChange={(v) => setForm({ ...form, supplier_id: v, purchase_order_id: null })}
                                    options={supplierOptions} placeholder="Select supplier…" />
                            </FormField>
                            <FormField label="Against PO">
                                <SearchableSelect value={form.purchase_order_id} onChange={pickPo}
                                    options={poOptions} />
                            </FormField>
                            <FormField label="Supplier invoice no" required>
                                <input value={form.invoice_no} onChange={(e) => setForm({ ...form, invoice_no: e.target.value })}
                                    className={inputClass} placeholder="as printed on their bill" />
                            </FormField>
                            <FormField label="Invoice date" required>
                                <input type="date" value={form.invoice_date}
                                    onChange={(e) => setForm({ ...form, invoice_date: e.target.value })} className={inputClass} />
                            </FormField>
                            <div className="flex items-center justify-between border-t pt-3">
                                <span className="text-sm text-muted-foreground">Invoice total (derived)</span>
                                <MoneyDisplay amount={total} className="text-lg font-semibold" />
                            </div>
                        </div>
                    </Section>

                    <Button className="mt-4 w-full" disabled={!valid} onClick={submit}>
                        <FileCheck className="h-4 w-4" /> {editing ? 'Save & re-match' : 'Enter & match'}
                    </Button>
                </div>
            </div>
        </AppLayout>
    );
}
