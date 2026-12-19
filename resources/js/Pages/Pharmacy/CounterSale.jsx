import { useMemo, useState } from 'react';
import { router } from '@inertiajs/react';
import { Pill, Plus, Trash2, TriangleAlert } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { FormField } from '@/src/components/ui/forms';
import { PatientSearch } from '@/src/components/medical/patient';
import { formatCurrency } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const inputClass = 'h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm';
const EMPTY_LINE = { drug_id: '', other_drug: '', quantity: '', quantity_unit: 'unit', counselling_note: '' };

/** B8.3 — counter sale (walk-in / OTC), PHASE 1: the bill. No
 *  prescription needed; the buyer may be a registered patient or a
 *  free-text name. Posting creates the pending dispensation + unpaid
 *  invoice — the buyer pays at /payments (B9.3), then the pharmacist
 *  hands the goods over from the queue (that's where controlled
 *  drugs get their second signature). */
export default function CounterSale({ drugOptions, patientSearchUrl }) {
    const [patient, setPatient] = useState(null);
    const [patientResults, setPatientResults] = useState([]);
    const [buyerName, setBuyerName] = useState('');
    const [lines, setLines] = useState([{ ...EMPTY_LINE }]);

    const searchPatients = async (q) => {
        const res = await fetch(`${patientSearchUrl}?q=${encodeURIComponent(q)}`);
        setPatientResults((await res.json()).rows ?? []);
    };

    const setLine = (idx, patch) =>
        setLines((ls) => ls.map((l, i) => (i === idx ? { ...l, ...patch } : l)));

    /** A8.24 preview — the category row wins for a registered patient;
     *  otherwise the generic row. null = unresolved (bills 0.00). */
    const priceOf = (l) => {
        const opt = drugOptions.find((d) => d.value === l.drug_id);
        if (!opt) return null; // free-text line — never priced
        const cat = patient?.patient_category_id;
        if (cat != null && opt.category_prices?.[cat] != null) return opt.category_prices[cat];
        return opt.price ?? null;
    };

    const priced = useMemo(() => lines.map((l) => {
        const unit = priceOf(l);
        const qty = parseFloat(l.quantity) || 0;
        return { unit, qty, total: unit != null ? unit * qty : 0, unresolved: !!l.drug_id && unit == null };
    }), [lines, patient, drugOptions]);

    const grandTotal = priced.reduce((s, p) => s + p.total, 0);

    const valid = lines.length > 0
        && lines.every((l) => (l.drug_id || l.other_drug.trim()) && parseFloat(l.quantity) > 0);

    const submit = () => router.post(url('pharmacy/sale'), {
        patient_id: patient?.id ?? null,
        buyer_name: patient ? null : buyerName || null,
        lines: lines.map((l) => ({
            drug_id: l.drug_id || null,
            other_drug: l.drug_id ? null : l.other_drug || null,
            quantity: parseFloat(l.quantity),
            quantity_unit: l.quantity_unit || 'unit',
            counselling_note: l.counselling_note || null,
        })),
    }, { preserveScroll: true, onSuccess: () => setLines([{ ...EMPTY_LINE }]) });

    return (
        <AppLayout
            title="Counter sale"
            description="Walk-in / OTC dispensing — no prescription. Stock, charge and audit behave exactly like a prescription dispense."
            breadcrumbs={[{ label: 'Pharmacy' }, { label: 'Queue', href: url('pharmacy') }, { label: 'Counter sale' }]}
        >
            <Section title="Buyer" description="Pick a registered patient, or leave blank and type a free-text buyer name.">
                <div className="grid gap-4 sm:grid-cols-2">
                    <div className="space-y-2">
                        <PatientSearch results={patientResults} onSearch={searchPatients}
                            onSelect={(p) => { setPatient(p); setBuyerName(''); }} />
                        {patient && (
                            <div className="flex items-center gap-2 rounded-md border bg-muted/40 px-3 py-2 text-sm">
                                <span className="font-medium">{patient.name}</span>
                                <Badge variant="outline">{patient.mrn}</Badge>
                                <button type="button" className="ml-auto text-xs text-muted-foreground underline"
                                    onClick={() => setPatient(null)}>clear</button>
                            </div>
                        )}
                    </div>
                    <FormField label="Buyer name" hint={patient ? 'Registered patient selected — name not needed' : 'Free-text when no patient record'}>
                        <input value={buyerName} maxLength={150} disabled={!!patient} className={inputClass}
                            onChange={(e) => setBuyerName(e.target.value)} />
                    </FormField>
                </div>
            </Section>

            <Section title={`Items (${lines.length})`} className="mt-6"
                actions={
                    <Button size="sm" variant="outline" onClick={() => setLines((ls) => [...ls, { ...EMPTY_LINE }])}>
                        <Plus className="h-4 w-4" /> Add line
                    </Button>
                }>
                <div className="space-y-3">
                    {lines.map((l, idx) => {
                        const p = priced[idx];
                        return (
                            <div key={idx} className="grid items-end gap-3 rounded-md border p-3 sm:grid-cols-12">
                                <FormField label="Drug" required={!l.other_drug.trim()} className="sm:col-span-4">
                                    <SearchableSelect value={l.drug_id} placeholder="— drug —"
                                        onChange={(v) => setLine(idx, { drug_id: v, other_drug: '' })}
                                        options={drugOptions} />
                                </FormField>
                                <FormField label="Other (no stock)" className="sm:col-span-3">
                                    <input value={l.other_drug} maxLength={200} disabled={!!l.drug_id}
                                        placeholder="Free-text item" className={inputClass}
                                        onChange={(e) => setLine(idx, { other_drug: e.target.value })} />
                                </FormField>
                                <FormField label="Qty" required className="sm:col-span-1">
                                    <input type="number" step="any" min="0" value={l.quantity} className={inputClass}
                                        onChange={(e) => setLine(idx, { quantity: e.target.value })} />
                                </FormField>
                                <FormField label="Unit" className="sm:col-span-1">
                                    <input value={l.quantity_unit} maxLength={15} className={inputClass}
                                        onChange={(e) => setLine(idx, { quantity_unit: e.target.value })} />
                                </FormField>
                                <FormField label="Counselling" className="sm:col-span-2">
                                    <input value={l.counselling_note} maxLength={500} className={inputClass}
                                        onChange={(e) => setLine(idx, { counselling_note: e.target.value })} />
                                </FormField>
                                <div className="sm:col-span-1 flex justify-end">
                                    <Button type="button" size="sm" variant="outline" disabled={lines.length === 1}
                                        onClick={() => setLines((ls) => ls.filter((_, i) => i !== idx))}>
                                        <Trash2 className="h-4 w-4" />
                                    </Button>
                                </div>
                                {l.drug_id && (
                                    <div className="col-span-full flex flex-wrap items-center justify-end gap-x-4 gap-y-1 border-t pt-2 text-sm">
                                        {p.unresolved ? (
                                            <span className="flex items-center gap-1 text-amber-700">
                                                <TriangleAlert className="h-3.5 w-3.5" />
                                                No approved price — this line bills 0.00 flagged price_unresolved
                                            </span>
                                        ) : (
                                            <>
                                                <span className="text-muted-foreground">
                                                    {formatCurrency(p.unit)} <span className="text-xs">/ {l.quantity_unit || 'unit'}</span>
                                                </span>
                                                <span className="text-muted-foreground">× {p.qty || 0}</span>
                                                <span className="font-semibold tabular-nums">= {formatCurrency(p.total)}</span>
                                            </>
                                        )}
                                    </div>
                                )}
                            </div>
                        );
                    })}
                </div>
            </Section>

            <div className="mt-4 flex flex-wrap items-center justify-end gap-x-8 gap-y-2 rounded-md border bg-muted/40 px-4 py-3">
                <div className="mr-auto text-sm text-muted-foreground">
                    Billed unpaid — the buyer settles at Payments before the handover.
                </div>
                <div className="text-right">
                    <div className="text-xs uppercase tracking-wide text-muted-foreground">Total payable</div>
                    <div className="text-xl font-semibold tabular-nums">{formatCurrency(grandTotal)}</div>
                </div>
                <Button onClick={submit} disabled={!valid}>
                    <Pill className="h-4 w-4" /> Post sale
                </Button>
            </div>
        </AppLayout>
    );
}
