import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { FilePlus2, PackageMinus, Trash2 } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { Alert } from '@/src/components/ui/feedback';
import { FormField } from '@/src/components/ui/forms';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { formatNumber } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const inputClass = 'h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm';

/** B10.11 — draft a supplier return: pick the store (I-9) and the
 *  supplier, then either anchor lines to his GRN receipts (qty caps
 *  at received − already returned, batch + cost ride the receipt) or
 *  add an ad-hoc line from a store batch. Dispatch is a second user's
 *  act on the document page (Z-4). */
export default function Form({ preset, stores, suppliers, reasons, drugs }) {
    const [storeId, setStoreId] = useState(preset?.store_id ?? (stores.length === 1 ? stores[0].id : ''));
    const [supplierId, setSupplierId] = useState(preset?.supplier_id ?? '');
    const [note, setNote] = useState('');
    const [grnLines, setGrnLines] = useState([]);
    const [picked, setPicked] = useState({});   // grn_item_id → {qty, reason_id, note}
    const [adhoc, setAdhoc] = useState([]);     // [{drug_id, batch_id, quantity, reason_id, note, batches}]
    const [errors, setErrors] = useState({});
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        setPicked({});
        if (!storeId || !supplierId) { setGrnLines([]); return; }
        fetch(url(`supplier-returns/grn-items?store_id=${storeId}&supplier_id=${supplierId}`))
            .then((r) => (r.ok ? r.json() : []))
            .then(setGrnLines)
            .catch(() => setGrnLines([]));
    }, [storeId, supplierId]);

    const setPick = (id, patch) => setPicked((p) => ({ ...p, [id]: { ...(p[id] ?? { qty: '', reason_id: '', note: '' }), ...patch } }));

    const addAdhoc = () => setAdhoc((ls) => [...ls, { drug_id: '', batch_id: '', quantity: '', reason_id: '', note: '', batches: [] }]);
    const patchAdhoc = (i, patch) => setAdhoc((ls) => ls.map((l, j) => (j === i ? { ...l, ...patch } : l)));
    const dropAdhoc = (i) => setAdhoc((ls) => ls.filter((_, j) => j !== i));
    const pickAdhocDrug = async (i, drugId) => {
        patchAdhoc(i, { drug_id: drugId, batch_id: '', batches: [] });
        if (!drugId || !storeId) return;
        const r = await fetch(url(`supplier-returns/batches?store_id=${storeId}&drug_id=${drugId}`));
        const batches = r.ok ? await r.json() : [];
        patchAdhoc(i, { batches });
    };

    const pickedCount = Object.values(picked).filter((p) => parseFloat(p.qty) > 0 && p.reason_id).length;
    const adhocValid = adhoc.every((l) => !l.drug_id || (l.batch_id && parseFloat(l.quantity) > 0 && l.reason_id));
    const adhocCount = adhoc.filter((l) => l.drug_id && l.batch_id && parseFloat(l.quantity) > 0 && l.reason_id).length;
    const valid = storeId && supplierId && (pickedCount + adhocCount) > 0 && adhocValid;

    const submit = () => {
        const items = [
            ...grnLines
                .filter((g) => picked[g.grn_item_id] && parseFloat(picked[g.grn_item_id].qty) > 0)
                .map((g) => ({
                    grn_item_id: g.grn_item_id,
                    quantity: parseFloat(picked[g.grn_item_id].qty),
                    adjustment_reason_id: picked[g.grn_item_id].reason_id,
                    note: picked[g.grn_item_id].note || null,
                })),
            ...adhoc
                .filter((l) => l.drug_id && l.batch_id)
                .map((l) => ({
                    drug_id: l.drug_id,
                    pharmacy_batch_id: l.batch_id,
                    quantity: parseFloat(l.quantity),
                    adjustment_reason_id: l.reason_id,
                    note: l.note || null,
                })),
        ];
        router.post(url('supplier-returns'), {
            store_id: storeId,
            supplier_id: supplierId,
            note: note || null,
            items,
        }, {
            onStart: () => setSaving(true),
            onFinish: () => setSaving(false),
            onError: (e) => setErrors(e),
        });
    };

    const reasonOpts = reasons.map((r) => ({ value: r.id, label: r.name }));

    return (
        <AppLayout
            title="New supplier return"
            description="Draft the goods going back — a second user dispatches it and the stock legs post (Z-4)."
            breadcrumbs={[{ label: 'Inventory' }, { label: 'Supplier returns', href: url('supplier-returns') }, { label: 'New' }]}
        >
            {stores.length === 0 ? (
                <Alert variant="warning" title="No store access"
                    description="You aren't assigned to any store (I-9) — ask an administrator to grant access before drafting returns." />
            ) : (
                <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                    <div className="space-y-4 lg:col-span-2">
                        <Section title="From / to whom">
                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <FormField label="Store" required error={errors.store_id}>
                                    <SearchableSelect value={storeId} onChange={setStoreId}
                                        options={stores.map((s) => ({ value: s.id, label: `${s.name} (${s.code})` }))} />
                                </FormField>
                                <FormField label="Supplier" required error={errors.supplier_id}>
                                    <SearchableSelect value={supplierId} onChange={setSupplierId}
                                        options={suppliers.map((s) => ({ value: s.id, label: s.name }))} />
                                </FormField>
                            </div>
                            <FormField label="Note" error={errors.note} className="mt-3">
                                <input value={note} onChange={(e) => setNote(e.target.value)} maxLength={500}
                                    placeholder="e.g. recall notice 12/2026" className={inputClass} />
                            </FormField>
                        </Section>

                        <Section title="Receipt-anchored lines"
                            description="Goods that came in on a GRN — qty caps at received minus already returned; the original batch and cost ride along (I-7).">
                            {!storeId || !supplierId ? (
                                <p className="text-sm text-muted-foreground">Pick a store and a supplier first.</p>
                            ) : grnLines.length === 0 ? (
                                <p className="text-sm text-muted-foreground">Nothing returnable — no received lines from this supplier in this store.</p>
                            ) : (
                                <table className="w-full text-sm">
                                    <thead>
                                        <tr className="border-b text-left text-xs text-muted-foreground">
                                            <th className="pb-2">Item / GRN · batch</th>
                                            <th className="pb-2 w-24 text-right">Returnable</th>
                                            <th className="pb-2 w-24 text-right">Qty</th>
                                            <th className="pb-2 w-48">Reason</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {grnLines.map((g) => (
                                            <tr key={g.grn_item_id} className="border-b last:border-0">
                                                <td className="py-2 pr-2">
                                                    <div className="font-medium">{g.drug}</div>
                                                    <div className="font-mono text-xs text-muted-foreground">
                                                        {g.grn_number} · batch {g.batch_no}
                                                        {g.expires_at ? ` · exp ${g.expires_at}` : ''}
                                                    </div>
                                                </td>
                                                <td className="py-2 text-right font-mono">{formatNumber(g.qty_returnable)}</td>
                                                <td className="py-2">
                                                    <input type="number" min="0" max={g.qty_returnable} step="any"
                                                        value={picked[g.grn_item_id]?.qty ?? ''}
                                                        onChange={(e) => setPick(g.grn_item_id, { qty: e.target.value })}
                                                        className={`${inputClass} text-right`} />
                                                </td>
                                                <td className="py-2 pl-2">
                                                    {parseFloat(picked[g.grn_item_id]?.qty) > 0 && (
                                                        <SearchableSelect value={picked[g.grn_item_id]?.reason_id ?? ''}
                                                            onChange={(v) => setPick(g.grn_item_id, { reason_id: v })}
                                                            options={reasonOpts} />
                                                    )}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            )}
                        </Section>

                        <Section title="Ad-hoc lines" description="Stock not anchored to a receipt — pick the exact batch leaving.">
                            {adhoc.map((l, i) => (
                                <div key={i} className="mb-3 grid grid-cols-1 gap-2 border-b pb-3 last:border-0 sm:grid-cols-4">
                                    <SearchableSelect value={l.drug_id} onChange={(v) => pickAdhocDrug(i, v)}
                                        options={drugs.map((d) => ({ value: d.id, label: d.label }))} />
                                    <SearchableSelect value={l.batch_id} onChange={(v) => patchAdhoc(i, { batch_id: v })}
                                        options={l.batches.map((b) => ({
                                            value: b.id,
                                            label: `${b.batch_no} · ${formatNumber(b.balance)}${b.expires_at ? ` · exp ${b.expires_at}` : ''}${b.quarantined ? ' · quarantined' : ''}`,
                                        }))} />
                                    <input type="number" min="0" step="any" value={l.quantity}
                                        onChange={(e) => patchAdhoc(i, { quantity: e.target.value })}
                                        placeholder="Qty" className={`${inputClass} text-right`} />
                                    <div className="flex items-center gap-1">
                                        <div className="grow">
                                            <SearchableSelect value={l.reason_id} onChange={(v) => patchAdhoc(i, { reason_id: v })}
                                                options={reasonOpts} />
                                        </div>
                                        <button type="button" onClick={() => dropAdhoc(i)}
                                            className="text-muted-foreground hover:text-red-600">
                                            <Trash2 className="h-4 w-4" />
                                        </button>
                                    </div>
                                </div>
                            ))}
                            <Button variant="outline" size="sm" onClick={addAdhoc}>
                                <FilePlus2 className="h-4 w-4" /> Add ad-hoc line
                            </Button>
                        </Section>
                    </div>

                    <div>
                        <Section title="Summary">
                            {errors.items && <p className="mb-2 text-sm text-red-600">{errors.items}</p>}
                            {errors.lines && <p className="mb-2 text-sm text-red-600">{errors.lines}</p>}
                            {errors.store && <p className="mb-2 text-sm text-red-600">{errors.store}</p>}
                            {errors.approval && <p className="mb-2 text-sm text-red-600">{errors.approval}</p>}
                            <div className="space-y-2 text-sm">
                                <div className="flex justify-between"><span className="text-muted-foreground">Anchored lines</span><span>{pickedCount}</span></div>
                                <div className="flex justify-between"><span className="text-muted-foreground">Ad-hoc lines</span><span>{adhocCount}</span></div>
                                <div className="flex justify-between"><span className="text-muted-foreground">Status on save</span><Badge variant="outline">draft</Badge></div>
                            </div>
                            <Button className="mt-4 w-full" disabled={!valid || saving} onClick={submit}>
                                <PackageMinus className="h-4 w-4" /> Save draft return
                            </Button>
                            <p className="mt-2 text-xs text-muted-foreground">
                                Dispatch happens on the return page — a second user releases the goods and the credit value crystallises (Z-4).
                            </p>
                        </Section>
                    </div>
                </div>
            )}
        </AppLayout>
    );
}
