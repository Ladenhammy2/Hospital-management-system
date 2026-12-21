import { router } from '@inertiajs/react';
import { useState } from 'react';
import { FilePlus2, Trash2 } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { Alert } from '@/src/components/ui/feedback';
import { FormField } from '@/src/components/ui/forms';
import { formatNumber } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const inputClass = 'h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm';

/** B10.7 — draft a transfer: pick the source (one of my assigned
 *  stores, I-9) and destination (any active store), then the lines.
 *  FEFO batch picks happen at dispatch, not here. */
export default function Form({ sourceStores, destinations, drugs }) {
    const [sourceId, setSourceId] = useState(sourceStores.length === 1 ? sourceStores[0].id : '');
    const [destId, setDestId] = useState('');
    const [note, setNote] = useState('');
    const [lines, setLines] = useState([{ drug_id: '', quantity: '' }]);
    const [errors, setErrors] = useState({});
    const [saving, setSaving] = useState(false);

    const destOptions = destinations
        .filter((s) => s.id !== Number(sourceId))
        .map((s) => ({ value: s.id, label: `${s.name} (${s.code})` }));

    const setLine = (i, patch) => setLines((ls) => ls.map((l, j) => (j === i ? { ...l, ...patch } : l)));
    const addLine = () => setLines((ls) => [...ls, { drug_id: '', quantity: '' }]);
    const dropLine = (i) => setLines((ls) => ls.filter((_, j) => j !== i));

    const valid = sourceId && destId && lines.length > 0
        && lines.every((l) => l.drug_id && parseFloat(l.quantity) > 0);

    const submit = () => router.post(url('transfers'), {
        source_store_id: sourceId,
        destination_store_id: destId,
        note: note || null,
        items: lines.map((l) => ({ drug_id: l.drug_id, quantity: parseFloat(l.quantity) })),
    }, {
        onStart: () => setSaving(true),
        onFinish: () => setSaving(false),
        onError: (e) => setErrors(e),
    });

    return (
        <AppLayout
            title="New transfer"
            description="Draft now — dispatch posts FEFO transfer_out legs at the source store."
            breadcrumbs={[{ label: 'Inventory' }, { label: 'Transfers', href: url('transfers') }, { label: 'New' }]}
        >
            {sourceStores.length === 0 ? (
                <Alert variant="warning" title="No store access"
                    description="You aren't assigned to any store (I-9) — ask an administrator to grant access before drafting transfers." />
            ) : (
                <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                    <div className="space-y-4 lg:col-span-2">
                        <Section title="Route">
                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <FormField label="From store" required error={errors.source_store_id}>
                                    <SearchableSelect value={sourceId} onChange={(v) => { setSourceId(v); if (Number(destId) === Number(v)) setDestId(''); }}
                                        options={sourceStores.map((s) => ({ value: s.id, label: `${s.name} (${s.code})` }))} />
                                </FormField>
                                <FormField label="To store" required error={errors.destination_store_id}>
                                    <SearchableSelect value={destId} onChange={setDestId} options={destOptions} />
                                </FormField>
                            </div>
                            <FormField label="Note" error={errors.note} className="mt-3">
                                <input value={note} onChange={(e) => setNote(e.target.value)} maxLength={500}
                                    placeholder="e.g. weekly ward top-up" className={inputClass} />
                            </FormField>
                        </Section>

                        <Section title="Lines" description="Quantities leave the source FEFO at dispatch — no batch picking here.">
                            {errors.items && <p className="mb-2 text-sm text-red-600">{errors.items}</p>}
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="border-b text-left text-xs text-muted-foreground">
                                        <th className="pb-2">Drug</th>
                                        <th className="pb-2 w-32 text-right">Qty</th>
                                        <th className="pb-2 w-10" />
                                    </tr>
                                </thead>
                                <tbody>
                                    {lines.map((l, i) => (
                                        <tr key={i} className="border-b last:border-0">
                                            <td className="py-2 pr-2">
                                                <SearchableSelect value={l.drug_id} onChange={(v) => setLine(i, { drug_id: v })}
                                                    options={drugs.map((d) => ({ value: d.id, label: d.label }))} />
                                                {errors[`items.${i}.drug_id`] && <p className="mt-1 text-xs text-red-600">{errors[`items.${i}.drug_id`]}</p>}
                                            </td>
                                            <td className="py-2">
                                                <input type="number" min="0" step="any" value={l.quantity}
                                                    onChange={(e) => setLine(i, { quantity: e.target.value })}
                                                    className={`${inputClass} text-right`} />
                                                {errors[`items.${i}.quantity`] && <p className="mt-1 text-xs text-red-600">{errors[`items.${i}.quantity`]}</p>}
                                            </td>
                                            <td className="py-2 pl-1 text-right">
                                                <button type="button" onClick={() => dropLine(i)} disabled={lines.length === 1}
                                                    className="text-muted-foreground hover:text-red-600 disabled:opacity-30">
                                                    <Trash2 className="h-4 w-4" />
                                                </button>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                            <Button variant="outline" size="sm" className="mt-3" onClick={addLine}>
                                <FilePlus2 className="h-4 w-4" /> Add line
                            </Button>
                        </Section>
                    </div>

                    <div>
                        <Section title="Summary">
                            <div className="space-y-2 text-sm">
                                <div className="flex justify-between"><span className="text-muted-foreground">Lines</span><span>{lines.filter((l) => l.drug_id).length}</span></div>
                                <div className="flex justify-between"><span className="text-muted-foreground">Total units</span>
                                    <span className="font-mono">{formatNumber(lines.reduce((s, l) => s + (parseFloat(l.quantity) || 0), 0))}</span></div>
                                <div className="flex justify-between"><span className="text-muted-foreground">Status on save</span><Badge variant="outline">draft</Badge></div>
                            </div>
                            <Button className="mt-4 w-full" disabled={!valid || saving} onClick={submit}>
                                Save draft transfer
                            </Button>
                            <p className="mt-2 text-xs text-muted-foreground">
                                Dispatch happens on the transfer page — the source store decrements FEFO then.
                            </p>
                        </Section>
                    </div>
                </div>
            )}
        </AppLayout>
    );
}
