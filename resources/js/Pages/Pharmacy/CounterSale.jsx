import { useEffect, useMemo, useState } from 'react';
import { router } from '@inertiajs/react';
import { Pill, Plus, Trash2, TriangleAlert, X } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { Input } from '@/src/components/ui/inputs';
import { FormField } from '@/src/components/ui/forms';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/src/components/ui/tables';
import { PatientSearch } from '@/src/components/medical/patient';
import { formatCurrency } from '@/src/lib/formatters';
import { cn } from '@/src/lib/utils';
import { url } from '@/src/lib/url';

const inputClass = 'h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm';
const EMPTY_LINE = {
    drug_id: '', other_drug: '',
    dose_amount: '', dose_unit: 'tab', frequency_id: '', duration_days: '',
    quantity: '', quantity_unit: 'tab', route_id: '', counselling_note: '',
};

/** B8.3 — counter sale (walk-in / OTC), PHASE 1: the bill. No
 *  prescription needed; the buyer may be a registered patient or a
 *  free-text name. Posting creates the pending dispensation + unpaid
 *  invoice — the buyer pays at /payments (B9.3), then the pharmacist
 *  hands the goods over from the queue (that's where controlled
 *  drugs get their second signature). */
export default function CounterSale({ drugOptions, patientSearchUrl, vocab, genders }) {
    const [buyerType, setBuyerType] = useState('walkin');
    const [patient, setPatient] = useState(null);
    const [patientResults, setPatientResults] = useState([]);
    const [buyer, setBuyer] = useState({ first_name: '', middle_name: '', last_name: '', age: '', gender_id: '' });
    const [lines, setLines] = useState([]);
    const [draft, setDraft] = useState({ ...EMPTY_LINE });
    const [qtyManual, setQtyManual] = useState(false);

    const searchPatients = async (q) => {
        const res = await fetch(`${patientSearchUrl}?q=${encodeURIComponent(q)}`);
        setPatientResults((await res.json()).rows ?? []);
    };

    /** A8.24 preview — the category row wins for a registered patient;
     *  otherwise the generic row. null = unresolved (bills 0.00). */
    const priceOf = (l) => {
        const opt = drugOptions.find((d) => d.value === l.drug_id);
        if (!opt) return null; // free-text line — never priced
        const cat = patient?.patient_category_id;
        if (cat != null && opt.category_prices?.[cat] != null) return opt.category_prices[cat];
        return opt.price ?? null;
    };

    const labelOf = (drugId) => drugOptions.find((d) => String(d.value) === String(drugId))?.label ?? '';

    const freqById = useMemo(
        () => Object.fromEntries((vocab?.frequencies ?? []).map((f) => [String(f.id ?? f.value), f])),
        [vocab]);
    const routeById = useMemo(
        () => Object.fromEntries((vocab?.routes ?? []).map((r) => [String(r.id ?? r.value), r])),
        [vocab]);

    const priced = useMemo(() => lines.map((l) => {
        const unit = priceOf(l);
        const qty = parseFloat(l.quantity) || 0;
        return { unit, qty, total: unit != null ? unit * qty : 0, unresolved: !!l.drug_id && unit == null };
    }), [lines, patient, drugOptions]);

    const grandTotal = priced.reduce((s, p) => s + p.total, 0);

    // qty = dose × times-per-day × days — same sig math as the
    // consultation composer (3 caps × BD(2/day) × 6d = 36).
    const qtyFormula = (() => {
        const dose = parseFloat(draft.dose_amount);
        const days = parseInt(draft.duration_days, 10);
        const tpd = parseFloat(freqById[String(draft.frequency_id)]?.times_per_day);
        return dose > 0 && tpd > 0 && days > 0 ? { dose, tpd, days, qty: dose * tpd * days } : null;
    })();
    // Auto-fill while untouched; a typed value wins until cleared.
    useEffect(() => {
        if (qtyFormula && !qtyManual) {
            setDraft((d) => ({ ...d, quantity: String(qtyFormula.qty) }));
        }
    }, [draft.dose_amount, draft.frequency_id, draft.duration_days]);

    const draftValid = (draft.drug_id || draft.other_drug.trim()) && parseFloat(draft.quantity) > 0;
    const draftPrice = priceOf(draft);
    const draftQty = parseFloat(draft.quantity) || 0;

    const addLine = () => {
        if (!draftValid) return;
        setLines((ls) => [...ls, { ...draft }]);
        setDraft({ ...EMPTY_LINE });
        setQtyManual(false);
    };

    const buyerValid = buyerType === 'patient'
        ? !!patient
        : !!(buyer.first_name.trim() && buyer.last_name.trim() && buyer.gender_id);

    const valid = buyerValid && lines.length > 0
        && lines.every((l) => (l.drug_id || l.other_drug.trim()) && parseFloat(l.quantity) > 0);

    const submit = () => router.post(url('pharmacy/sale'), {
        buyer_type: buyerType,
        patient_id: buyerType === 'patient' ? patient?.id ?? null : null,
        buyer_first_name: buyerType === 'walkin' ? buyer.first_name.trim() : null,
        buyer_middle_name: buyerType === 'walkin' ? buyer.middle_name.trim() || null : null,
        buyer_last_name: buyerType === 'walkin' ? buyer.last_name.trim() : null,
        buyer_age: buyerType === 'walkin' && buyer.age !== '' ? parseInt(buyer.age, 10) : null,
        buyer_gender_id: buyerType === 'walkin' ? buyer.gender_id || null : null,
        lines: lines.map((l) => ({
            drug_id: l.drug_id || null,
            other_drug: l.drug_id ? null : l.other_drug || null,
            dose_amount: l.dose_amount || null,
            dose_unit: l.dose_unit || null,
            frequency_id: l.frequency_id || null,
            duration_days: l.duration_days || null,
            quantity: parseFloat(l.quantity),
            quantity_unit: l.quantity_unit || 'unit',
            route_id: l.route_id || null,
            counselling_note: l.counselling_note || null,
        })),
    }, {
        preserveScroll: true,
        onSuccess: () => {
            setLines([]); setDraft({ ...EMPTY_LINE }); setQtyManual(false);
            setPatient(null); setBuyer({ first_name: '', middle_name: '', last_name: '', age: '', gender_id: '' });
        },
    });

    return (
        <AppLayout
            title="Counter sale"
            description="Walk-in / OTC dispensing — no prescription. Stock, charge and audit behave exactly like a prescription dispense."
            breadcrumbs={[{ label: 'Pharmacy' }, { label: 'Queue', href: url('pharmacy') }, { label: 'Counter sale' }]}
        >
            <Section title="Buyer" description="A registered patient keeps their file link — their category price applies; a walk-in is captured as a name + gender.">
                <div className="mb-4 inline-flex rounded-md border bg-muted/40 p-0.5">
                    {[['patient', 'Registered patient'], ['walkin', 'Walk-in customer']].map(([v, label]) => (
                        <button key={v} type="button" onClick={() => setBuyerType(v)}
                            className={cn('rounded px-3 py-1.5 text-sm transition-colors',
                                buyerType === v ? 'bg-[#0d6b58] text-white' : 'text-muted-foreground hover:text-foreground')}>
                            {label}
                        </button>
                    ))}
                </div>

                {buyerType === 'patient' ? (
                    <div className="space-y-2">
                        <PatientSearch results={patientResults} onSearch={searchPatients}
                            onSelect={(p) => setPatient(p)} />
                        {patient ? (
                            <div className="flex items-center gap-2 rounded-md border bg-muted/40 px-3 py-2 text-sm">
                                <span className="font-medium">{patient.name}</span>
                                <Badge variant="outline">{patient.mrn}</Badge>
                                <button type="button" className="ml-auto text-xs text-muted-foreground underline"
                                    onClick={() => setPatient(null)}>clear</button>
                            </div>
                        ) : (
                            <p className="text-xs text-muted-foreground">Search by name, MRN or phone — the patient must be picked to post the sale.</p>
                        )}
                    </div>
                ) : (
                    <div className="grid gap-4 sm:grid-cols-3">
                        <FormField label="First name" required>
                            <input value={buyer.first_name} maxLength={100} className={inputClass}
                                onChange={(e) => setBuyer((b) => ({ ...b, first_name: e.target.value }))} />
                        </FormField>
                        <FormField label="Second name">
                            <input value={buyer.middle_name} maxLength={100} className={inputClass}
                                onChange={(e) => setBuyer((b) => ({ ...b, middle_name: e.target.value }))} />
                        </FormField>
                        <FormField label="Last name" required>
                            <input value={buyer.last_name} maxLength={100} className={inputClass}
                                onChange={(e) => setBuyer((b) => ({ ...b, last_name: e.target.value }))} />
                        </FormField>
                        <FormField label="Age">
                            <input type="number" min="0" max="150" value={buyer.age} className={inputClass}
                                onChange={(e) => setBuyer((b) => ({ ...b, age: e.target.value }))} />
                        </FormField>
                        <FormField label="Gender" required>
                            <SearchableSelect value={buyer.gender_id} placeholder="— gender —"
                                onChange={(v) => setBuyer((b) => ({ ...b, gender_id: v }))}
                                options={genders ?? []} />
                        </FormField>
                    </div>
                )}
            </Section>

            <Section title="Items" count={lines.length} className="mt-6">
                {/* Committed lines — same script-line table as the
                    consultation prescriptions. */}
                {lines.length > 0 ? (
                    <div className="overflow-x-auto">
                        <Table className="min-w-[820px]">
                            <TableHeader>
                                <TableRow className="text-[10px] uppercase tracking-wide">
                                    <TableHead className="h-8 px-2">Medicine</TableHead>
                                    <TableHead className="h-8 px-2">Dose</TableHead>
                                    <TableHead className="h-8 px-2">Measure</TableHead>
                                    <TableHead className="h-8 px-2">Freq</TableHead>
                                    <TableHead className="h-8 px-2">Days</TableHead>
                                    <TableHead className="h-8 px-2">Qty</TableHead>
                                    <TableHead className="h-8 px-2">Route</TableHead>
                                    <TableHead className="h-8 px-2">Instructions</TableHead>
                                    <TableHead className="h-8 px-2 text-right">Price</TableHead>
                                    <TableHead className="h-8 px-2 text-right">Total</TableHead>
                                    <TableHead className="h-8 w-9" />
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {lines.map((l, idx) => {
                                    const p = priced[idx];
                                    return (
                                        <TableRow key={idx} className="align-top">
                                            <TableCell className="px-2 py-2">
                                                <div className="font-medium">
                                                    {l.drug_id ? labelOf(l.drug_id) : l.other_drug}
                                                </div>
                                                <div className="mt-1 flex flex-wrap items-center gap-1.5">
                                                    {!l.drug_id && (
                                                        <Badge variant="outline" className="text-[10px]">unlisted — not stocked</Badge>
                                                    )}
                                                    {p.unresolved && (
                                                        <Badge variant="warning" className="gap-1 text-[10px]">
                                                            <TriangleAlert className="h-3 w-3" /> no approved price — bills 0.00
                                                        </Badge>
                                                    )}
                                                </div>
                                            </TableCell>
                                            <TableCell className="whitespace-nowrap px-2 py-2">{l.dose_amount || '—'}</TableCell>
                                            <TableCell className="whitespace-nowrap px-2 py-2">{l.dose_unit || '—'}</TableCell>
                                            <TableCell className="whitespace-nowrap px-2 py-2">
                                                {freqById[String(l.frequency_id)]?.label ?? '—'}
                                            </TableCell>
                                            <TableCell className="whitespace-nowrap px-2 py-2 text-center">{l.duration_days || '—'}</TableCell>
                                            <TableCell className="whitespace-nowrap px-2 py-2">
                                                {l.quantity} {l.quantity_unit || 'unit'}
                                            </TableCell>
                                            <TableCell className="whitespace-nowrap px-2 py-2">
                                                {routeById[String(l.route_id)]?.label ?? '—'}
                                            </TableCell>
                                            <TableCell className="px-2 py-2">{l.counselling_note || '—'}</TableCell>
                                            <TableCell className="whitespace-nowrap px-2 py-2 text-right tabular-nums">
                                                {p.unit != null ? formatCurrency(p.unit) : '—'}
                                            </TableCell>
                                            <TableCell className="whitespace-nowrap px-2 py-2 text-right font-medium tabular-nums">
                                                {formatCurrency(p.total)}
                                            </TableCell>
                                            <TableCell className="px-2 py-2">
                                                <button type="button" onClick={() => setLines((ls) => ls.filter((_, i) => i !== idx))}
                                                    className="text-muted-foreground hover:text-red-600">
                                                    <Trash2 className="h-4 w-4" />
                                                </button>
                                            </TableCell>
                                        </TableRow>
                                    );
                                })}
                            </TableBody>
                        </Table>
                    </div>
                ) : (
                    <p className="text-xs text-muted-foreground">No lines yet.</p>
                )}

                {/* The entry row — one line: medicine | dose | freq | days |
                    qty | route, then instructions + the unlisted fallback
                    below — the same composer as the consultation page. */}
                <div className="mt-3 space-y-2 rounded-md border border-teal-200 bg-teal-50/40 p-3">
                    <div className="text-xs font-medium text-muted-foreground">Add line — same columns as the script</div>

                    <div className="grid grid-cols-12 items-start gap-2">
                        <div className="col-span-12 xl:col-span-3">
                            <SearchableSelect value={draft.drug_id}
                                placeholder="Medicine…"
                                optionsClassName="left-0 right-auto w-max min-w-full max-w-96"
                                onChange={(v) => setDraft((d) => ({ ...d, drug_id: v, other_drug: '' }))}
                                options={drugOptions} />
                        </div>
                        <div className="col-span-6 flex gap-1 xl:col-span-2">
                            <Input type="number" step="any" min="0" placeholder="Dose" value={draft.dose_amount}
                                onChange={(e) => setDraft((d) => ({ ...d, dose_amount: e.target.value }))} />
                            <SearchableSelect value={draft.dose_unit} className="w-24"
                                onChange={(v) => setDraft((d) => ({ ...d, dose_unit: v }))}
                                options={vocab?.dose_units ?? []} />
                        </div>
                        <div className="col-span-6 xl:col-span-1">
                            <SearchableSelect value={draft.frequency_id}
                                placeholder="Freq"
                                onChange={(v) => setDraft((d) => ({ ...d, frequency_id: v }))}
                                options={vocab?.frequencies ?? []} />
                        </div>
                        <div className="col-span-3 xl:col-span-1">
                            <Input type="number" min="1" placeholder="Days" value={draft.duration_days}
                                onChange={(e) => setDraft((d) => ({ ...d, duration_days: e.target.value }))} />
                        </div>
                        <div className="col-span-3 xl:col-span-2">
                            <div className="flex gap-1">
                                <Input type="number" step="any" min="0" placeholder="Qty" value={draft.quantity}
                                    onChange={(e) => {
                                        // Manual edit pauses the auto-fill
                                        // until the field is cleared again.
                                        setQtyManual(e.target.value !== '');
                                        setDraft((d) => ({ ...d, quantity: e.target.value }));
                                    }} />
                                <SearchableSelect value={draft.quantity_unit} className="w-24"
                                    onChange={(v) => setDraft((d) => ({ ...d, quantity_unit: v }))}
                                    options={vocab?.quantity_units ?? []} />
                            </div>
                            {qtyFormula && (
                                <div className="mt-0.5 text-[10px] text-muted-foreground">
                                    {qtyManual ? 'auto:' : '='} {qtyFormula.dose} × {qtyFormula.tpd}/day × {qtyFormula.days}d
                                    {qtyManual ? ` = ${qtyFormula.qty}` : ''}
                                </div>
                            )}
                        </div>
                        <div className="col-span-6 xl:col-span-3">
                            <SearchableSelect value={draft.route_id}
                                placeholder="Route…"
                                optionsClassName="left-auto right-0 w-max min-w-full max-w-80"
                                onChange={(v) => setDraft((d) => ({ ...d, route_id: v }))}
                                options={vocab?.routes ?? []} />
                        </div>
                    </div>

                    <div className="grid grid-cols-12 items-center gap-2">
                        <div className="col-span-12 xl:col-span-5">
                            <Input value={draft.counselling_note} maxLength={500}
                                placeholder="Instructions — e.g. after food, at night (optional)"
                                onChange={(e) => setDraft((d) => ({ ...d, counselling_note: e.target.value }))} />
                        </div>
                        <div className="col-span-12 xl:col-span-3">
                            <Input value={draft.other_drug} maxLength={200} disabled={!!draft.drug_id}
                                placeholder="Unlisted item — free text, no stock"
                                onChange={(e) => setDraft((d) => ({ ...d, other_drug: e.target.value }))} />
                        </div>
                        <div className="col-span-12 flex items-center justify-end gap-3 xl:col-span-4">
                            {/* A8.24 line preview — what this line posts to
                                the unpaid bill (buyer's category price). */}
                            {draft.drug_id && (
                                draftPrice == null ? (
                                    <span className="flex items-center gap-1 text-xs text-amber-700">
                                        <TriangleAlert className="h-3.5 w-3.5" /> bills 0.00 — unpriced
                                    </span>
                                ) : (
                                    <span className="text-sm">
                                        <span className="text-muted-foreground">
                                            {formatCurrency(draftPrice)} × {draftQty}
                                        </span>
                                        {' = '}
                                        <span className="font-semibold tabular-nums">
                                            {formatCurrency(draftPrice * draftQty)}
                                        </span>
                                    </span>
                                )
                            )}
                            <Button size="sm" onClick={addLine} disabled={!draftValid}>
                                <Plus className="h-3.5 w-3.5" /> Add line
                            </Button>
                            <Button size="sm" variant="outline"
                                onClick={() => { setDraft({ ...EMPTY_LINE }); setQtyManual(false); }}>
                                <X className="h-3.5 w-3.5" /> Clear
                            </Button>
                        </div>
                    </div>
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
