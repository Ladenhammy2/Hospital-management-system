import { useMemo, useState } from 'react';
import { router } from '@inertiajs/react';
import { Pill, Plus, ShieldCheck, Trash2 } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { FormField } from '@/src/components/ui/forms';
import { PatientSearch } from '@/src/components/medical/patient';
import { url } from '@/src/lib/url';

const inputClass = 'h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm';
const EMPTY_LINE = { drug_id: '', other_drug: '', quantity: '', quantity_unit: 'unit', counselling_note: '' };

/** B8.3 — counter sale (walk-in / OTC). No prescription needed; the
 *  buyer may be a registered patient or a free-text name. Controlled
 *  drugs still force the double signature — OTC ≠ uncontrolled. Stock
 *  draws FEFO and the invoice posts in the same transaction (I-4). */
export default function CounterSale({ drugOptions, flow, staffOptions, paymentMethods, patientSearchUrl }) {
    const [patient, setPatient] = useState(null);
    const [patientResults, setPatientResults] = useState([]);
    const [buyerName, setBuyerName] = useState('');
    const [lines, setLines] = useState([{ ...EMPTY_LINE }]);
    const [witness, setWitness] = useState({ witness_id: '', witness_password: '' });
    const [payment, setPayment] = useState({ amount: '', method: 'cash', enabled: flow === 'pay_first' });

    const searchPatients = async (q) => {
        const res = await fetch(`${patientSearchUrl}?q=${encodeURIComponent(q)}`);
        setPatientResults((await res.json()).rows ?? []);
    };

    const setLine = (idx, patch) =>
        setLines((ls) => ls.map((l, i) => (i === idx ? { ...l, ...patch } : l)));

    const needsWitness = useMemo(() => lines.some((l) =>
        drugOptions.find((d) => d.value === l.drug_id)?.controlled
    ), [lines, drugOptions]);

    const valid = lines.length > 0
        && lines.every((l) => (l.drug_id || l.other_drug.trim()) && parseFloat(l.quantity) > 0)
        && (!needsWitness || (witness.witness_id && witness.witness_password.trim()))
        && (flow !== 'pay_first' || (parseFloat(payment.amount) > 0 && payment.method));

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
        witness_id: needsWitness ? witness.witness_id : null,
        witness_password: needsWitness ? witness.witness_password : null,
        payment: payment.enabled && parseFloat(payment.amount) > 0
            ? { amount: parseFloat(payment.amount), method: payment.method } : null,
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
                    {lines.map((l, idx) => (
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
                        </div>
                    ))}
                </div>
            </Section>

            {needsWitness && (
                <Section title={
                    <div className="flex items-center gap-2">
                        <ShieldCheck className="h-4 w-4 text-violet-700" />
                        <span>Second signature required</span>
                    </div>
                } className="mt-6" description="A controlled drug is on this sale — a different user must countersign (Z-4).">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <FormField label="Witness" required>
                            <SearchableSelect value={witness.witness_id} placeholder="— user —"
                                onChange={(v) => setWitness((w) => ({ ...w, witness_id: v }))}
                                options={staffOptions.map((u) => ({ value: u.id, label: u.name }))} />
                        </FormField>
                        <FormField label="Witness password" required>
                            <input type="password" value={witness.witness_password} className={inputClass}
                                onChange={(e) => setWitness((w) => ({ ...w, witness_password: e.target.value }))} />
                        </FormField>
                    </div>
                </Section>
            )}

            <Section title="Payment" className="mt-6"
                description={flow === 'pay_first'
                    ? 'Pay-first flow — the invoice must be covered with this sale.'
                    : 'Optional — attach a payment or leave the invoice unpaid.'}>
                <div className="grid gap-4 sm:grid-cols-3">
                    <FormField label="Collect now">
                        <label className="flex h-9 items-center gap-2 text-sm">
                            <input type="checkbox" checked={payment.enabled} disabled={flow === 'pay_first'}
                                onChange={(e) => setPayment((p) => ({ ...p, enabled: e.target.checked }))} />
                            {flow === 'pay_first' ? 'Required (pay-first flow)' : 'Attach payment'}
                        </label>
                    </FormField>
                    <FormField label="Amount" required={flow === 'pay_first'}>
                        <input type="number" step="any" min="0" value={payment.amount}
                            disabled={!payment.enabled} className={inputClass}
                            onChange={(e) => setPayment((p) => ({ ...p, amount: e.target.value }))} />
                    </FormField>
                    <FormField label="Method" required={flow === 'pay_first'}>
                        <SearchableSelect value={payment.method} disabled={!payment.enabled}
                            onChange={(v) => setPayment((p) => ({ ...p, method: v }))}
                            options={paymentMethods.map((m) => ({ value: m, label: m }))} />
                    </FormField>
                </div>
            </Section>

            <div className="mt-6 flex justify-end">
                <Button onClick={submit} disabled={!valid}>
                    <Pill className="h-4 w-4" /> Post sale
                </Button>
            </div>
        </AppLayout>
    );
}
