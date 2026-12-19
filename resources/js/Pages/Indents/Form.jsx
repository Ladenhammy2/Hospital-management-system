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

/** B10.8 — raise an indent: your department asks a store for stock.
 *  Approving/issuing is the store's side — FEFO picks happen at issue. */
export default function Form({ departments, stores, drugs }) {
    const [deptId, setDeptId] = useState(departments.length === 1 ? departments[0].id : '');
    const [storeId, setStoreId] = useState('');
    const [neededBy, setNeededBy] = useState('');
    const [note, setNote] = useState('');
    const [lines, setLines] = useState([{ drug_id: '', quantity: '', note: '' }]);
    const [errors, setErrors] = useState({});
    const [saving, setSaving] = useState(false);

    const setLine = (i, patch) => setLines((ls) => ls.map((l, j) => (j === i ? { ...l, ...patch } : l)));
    const addLine = () => setLines((ls) => [...ls, { drug_id: '', quantity: '', note: '' }]);
    const dropLine = (i) => setLines((ls) => ls.filter((_, j) => j !== i));

    const valid = deptId && storeId && lines.length > 0
        && lines.every((l) => l.drug_id && parseFloat(l.quantity) > 0);

    const submit = (asSubmit) => router.post(url('indents'), {
        department_id: deptId, store_id: storeId,
        needed_by: neededBy || null, note: note || null, submit: asSubmit,
        items: lines.map((l) => ({ drug_id: l.drug_id, quantity: parseFloat(l.quantity), note: l.note || null })),
    }, {
        onStart: () => setSaving(true),
        onFinish: () => setSaving(false),
        onError: (e) => setErrors(e),
    });

    return (
        <AppLayout
            title="New indent"
            description="Ask a store to supply your department — approval and issue happen store-side."
            breadcrumbs={[{ label: 'Inventory' }, { label: 'Indents', href: url('indents') }, { label: 'New' }]}
        >
            {departments.length === 0 ? (
                <Alert variant="warning" title="No department membership"
                    description="You aren't a member of any department — indents come from your own departments." />
            ) : (
                <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                    <div className="space-y-4 lg:col-span-2">
                        <Section title="Request">
                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <FormField label="Department" required error={errors.department_id}>
                                    <SearchableSelect value={deptId} onChange={setDeptId}
                                        options={departments.map((d) => ({ value: d.id, label: `${d.name} (${d.code})` }))} />
                                </FormField>
                                <FormField label="From store" required error={errors.store_id}>
                                    <SearchableSelect value={storeId} onChange={setStoreId}
                                        options={stores.map((s) => ({ value: s.id, label: `${s.name} (${s.code})` }))} />
                                </FormField>
                            </div>
                            <div className="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <FormField label="Needed by" error={errors.needed_by}>
                                    <input type="date" value={neededBy} onChange={(e) => setNeededBy(e.target.value)} className={inputClass} />
                                </FormField>
                                <FormField label="Note" error={errors.note}>
                                    <input value={note} onChange={(e) => setNote(e.target.value)} maxLength={500}
                                        placeholder="e.g. crash-cart restock" className={inputClass} />
                                </FormField>
                            </div>
                        </Section>

                        <Section title="Lines" description="The store picks batches FEFO when issuing — just say what you need.">
                            {errors.items && <p className="mb-2 text-sm text-red-600">{errors.items}</p>}
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="border-b text-left text-xs text-muted-foreground">
                                        <th className="pb-2">Drug</th>
                                        <th className="pb-2 w-28 text-right">Qty</th>
                                        <th className="pb-2">Note</th>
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
                                            <td className="py-2 pr-2">
                                                <input type="number" min="0" step="any" value={l.quantity}
                                                    onChange={(e) => setLine(i, { quantity: e.target.value })}
                                                    className={`${inputClass} text-right`} />
                                                {errors[`items.${i}.quantity`] && <p className="mt-1 text-xs text-red-600">{errors[`items.${i}.quantity`]}</p>}
                                            </td>
                                            <td className="py-2 pr-2">
                                                <input value={l.note} onChange={(e) => setLine(i, { note: e.target.value })}
                                                    maxLength={300} className={inputClass} />
                                            </td>
                                            <td className="py-2 text-right">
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
                            </div>
                            <Button className="mt-4 w-full" disabled={!valid || saving} onClick={() => submit(true)}>
                                Raise & submit
                            </Button>
                            <Button className="mt-2 w-full" variant="outline" disabled={!valid || saving} onClick={() => submit(false)}>
                                Save as draft
                            </Button>
                        </Section>
                    </div>
                </div>
            )}
        </AppLayout>
    );
}
