import { useMemo, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { ArrowLeft, Plus, Send, Trash2 } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { FormField } from '@/src/components/ui/forms';
import { Alert } from '@/src/components/ui/feedback';
import { url } from '@/src/lib/url';

const inputClass = 'h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm';

/** B10.1 — raise or edit a requisition. The store is resolved from
 *  the actor's I-9 assignments server-side; the picker only appears
 *  when they hold more than one. Editing is drafts-only — the number
 *  and store are immutable, the line set rewrites on save. */
export default function RequisitionForm({ stores, drugs, suppliers, requisition = null }) {
    const editing = !!requisition;
    const [form, setForm] = useState({
        store_id: requisition?.store_id ?? stores[0]?.id ?? null,
        supplier_id: requisition?.supplier_id ?? null,
        needed_by: requisition?.needed_by ?? '',
        note: requisition?.note ?? '',
    });
    const [lines, setLines] = useState(
        requisition?.items?.length
            ? requisition.items.map((i) => ({ drug_id: i.drug_id, quantity: String(i.quantity), note: i.note ?? '' }))
            : [{ drug_id: null, quantity: '', note: '' }]
    );
    const [errors, setErrors] = useState({});

    const drugOptions = useMemo(() => drugs.map((d) => ({ value: d.id, label: d.label })), [drugs]);
    const storeOptions = useMemo(() => stores.map((s) => ({
        value: s.id, label: `${s.code} — ${s.name}`,
    })), [stores]);
    const supplierOptions = useMemo(() => suppliers.map((s) => ({
        value: s.id, label: s.name,
    })), [suppliers]);

    const setLine = (i, patch) => setLines((ls) => ls.map((l, k) => (k === i ? { ...l, ...patch } : l)));
    const addLine = () => setLines((ls) => [...ls, { drug_id: null, quantity: '', note: '' }]);
    const dropLine = (i) => setLines((ls) => ls.filter((_, k) => k !== i));

    const valid = form.supplier_id && lines.some((l) => l.drug_id && parseFloat(l.quantity) > 0);
    // A submitted requisition saves edits in place — the submit button
    // only offers when there's still a draft to hand off.
    const canSubmit = !editing || requisition.status === 'draft';

    const payload = (submitFlag) => ({
        supplier_id: form.supplier_id,
        needed_by: form.needed_by || null,
        note: form.note || null,
        submit: submitFlag,
        lines: lines.filter((l) => l.drug_id && parseFloat(l.quantity) > 0).map((l) => ({
            drug_id: l.drug_id, quantity: parseFloat(l.quantity), note: l.note || null,
        })),
    });

    const submit = (submitFlag) => editing
        ? router.put(url(`procurement/requisitions/${requisition.id}`), payload(submitFlag), { onError: setErrors })
        : router.post(url('procurement/requisitions'), { ...payload(submitFlag), store_id: form.store_id }, { onError: setErrors });

    return (
        <AppLayout
            title={editing ? `Edit requisition ${requisition.number}` : 'New requisition'}
            description={editing
                ? 'Editable until approved — the line set rewrites on save; the prior version stays in the audit trail.'
                : 'List what the store needs — approval by a second user converts it into a purchasable need.'}
            breadcrumbs={[{ label: 'Inventory' }, { label: 'Requisitions', href: url('procurement/requisitions') }, { label: editing ? 'Edit' : 'New' }]}
        >
            <div className="mb-4">
                <Button variant="ghost" size="sm" asChild>
                    <Link href={url('procurement/requisitions')}><ArrowLeft className="h-4 w-4" /> Back</Link>
                </Button>
            </div>

            {stores.length === 0 && (
                <Alert variant="warning" className="mb-4"
                    title="No store assigned"
                    description="You aren't assigned to any store (I-9). An administrator must grant store access on your user profile before you can raise requisitions." />
            )}
            {errors.lines && <Alert variant="destructive" className="mb-4" title="Check the lines" description={errors.lines} />}

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <div className="lg:col-span-2">
                    <Section title="Lines" description="Drug and quantity needed — prices are negotiated on the purchase order.">
                        <div className="space-y-2">
                            {lines.map((l, i) => (
                                <div key={i} className="grid grid-cols-12 items-end gap-2">
                                    <div className="col-span-6">
                                        <FormField label={i === 0 ? 'Drug' : ''} required={i === 0}>
                                            <SearchableSelect value={l.drug_id} onChange={(v) => setLine(i, { drug_id: v })}
                                                options={drugOptions} placeholder="Select drug…" />
                                        </FormField>
                                    </div>
                                    <div className="col-span-2">
                                        <FormField label={i === 0 ? 'Qty' : ''} required={i === 0}>
                                            <input type="number" min="0" step="any" value={l.quantity}
                                                onChange={(e) => setLine(i, { quantity: e.target.value })} className={inputClass} />
                                        </FormField>
                                    </div>
                                    <div className="col-span-3">
                                        <FormField label={i === 0 ? 'Note' : ''}>
                                            <input value={l.note} onChange={(e) => setLine(i, { note: e.target.value })}
                                                className={inputClass} placeholder="optional" />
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
                    <Section title="Details">
                        <div className="space-y-3">
                            {!editing && stores.length > 1 && (
                                <FormField label="Store" required>
                                    <SearchableSelect value={form.store_id} onChange={(v) => setForm({ ...form, store_id: v })}
                                        options={storeOptions} />
                                </FormField>
                            )}
                            <FormField label="Supplier" required error={errors.supplier_id}
                                hint="The intended vendor — the purchase order must go to this supplier.">
                                <SearchableSelect value={form.supplier_id} onChange={(v) => setForm({ ...form, supplier_id: v })}
                                    options={supplierOptions} placeholder="Select supplier…" />
                            </FormField>
                            <FormField label="Needed by">
                                <input type="date" value={form.needed_by}
                                    onChange={(e) => setForm({ ...form, needed_by: e.target.value })} className={inputClass} />
                            </FormField>
                            <FormField label="Note">
                                <textarea value={form.note} onChange={(e) => setForm({ ...form, note: e.target.value })}
                                    rows={3} className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm" />
                            </FormField>
                        </div>
                    </Section>

                    <div className="mt-4 space-y-2">
                        {canSubmit && (
                            <Button className="w-full" disabled={!valid || stores.length === 0} onClick={() => submit(true)}>
                                <Send className="h-4 w-4" /> {editing ? 'Save & submit for approval' : 'Submit for approval'}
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
