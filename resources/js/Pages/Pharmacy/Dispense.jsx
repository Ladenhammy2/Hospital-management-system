import { useMemo, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { ArrowLeft, Pill, Repeat2, ShieldCheck, TriangleAlert } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { FormField } from '@/src/components/ui/forms';
import { formatDateTime, formatNumber } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

const inputClass = 'h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm';

/** B8.2 — the dispense desk. Lines default to full remaining quantity
 *  on FEFO-suggested batches; partial issue is allowed (B8.4), manual
 *  batch picks need a reason (I-2), substitutions need a reason (B8.4),
 *  controlled drugs force a verified second signature (decision), and
 *  pay-first flow blocks until the invoice is covered (setting). */
export default function Dispense({ rx, items, flow, drugOptions, staffOptions, paymentMethods }) {
    // Per-line working state: enabled lines with editable qty/picks.
    const [lines, setLines] = useState(() => items.map((i) => ({
        rx_item_id: i.id,
        quantity: i.remaining,
        checked: i.remaining > 0,
        manual: false,
        batches: [], // manual picks [{batch_id, quantity}]
        pick_reason: '',
        substitute: false,
        substitute_drug_id: '',
        substitution_reason: '',
        counselling_note: '',
    })));
    const [witness, setWitness] = useState({ witness_id: '', witness_password: '' });
    const [payment, setPayment] = useState({ amount: '', method: 'cash', enabled: flow === 'pay_first' });

    const setLine = (idx, patch) =>
        setLines((ls) => ls.map((l, i) => (i === idx ? { ...l, ...patch } : l)));

    const activeLines = lines.filter((l) => l.checked && parseFloat(l.quantity) > 0);
    const needsWitness = useMemo(() => activeLines.some((l) => {
        const item = items.find((i) => i.id === l.rx_item_id);
        if (!item) return false;
        if (l.substitute && l.substitute_drug_id) {
            return drugOptions.find((d) => d.value === l.substitute_drug_id)?.controlled;
        }
        return item.controlled;
    }), [activeLines, items, drugOptions]);

    const valid = activeLines.length > 0
        && activeLines.every((l) => {
            if (l.manual) {
                const sum = l.batches.reduce((s, b) => s + (parseFloat(b.quantity) || 0), 0);
                if (sum + 0.005 < parseFloat(l.quantity)) return false;
                if (!l.pick_reason.trim()) return false;
            }
            if (l.substitute && (!l.substitute_drug_id || !l.substitution_reason.trim())) return false;
            return true;
        })
        && (!needsWitness || (witness.witness_id && witness.witness_password.trim()))
        && (flow !== 'pay_first' || (parseFloat(payment.amount) > 0 && payment.method));

    const submit = () => {
        router.post(url(`pharmacy/prescriptions/${rx.id}/dispense`), {
            lines: activeLines.map((l) => ({
                rx_item_id: l.rx_item_id,
                quantity: parseFloat(l.quantity),
                batches: l.manual
                    ? l.batches.filter((b) => b.batch_id && parseFloat(b.quantity) > 0)
                        .map((b) => ({ batch_id: b.batch_id, quantity: parseFloat(b.quantity) }))
                    : null,
                pick_reason: l.manual ? l.pick_reason : null,
                substitute_drug_id: l.substitute ? l.substitute_drug_id || null : null,
                substitution_reason: l.substitute ? l.substitution_reason : null,
                counselling_note: l.counselling_note || null,
            })),
            witness_id: needsWitness ? witness.witness_id : null,
            witness_password: needsWitness ? witness.witness_password : null,
            payment: payment.enabled && parseFloat(payment.amount) > 0
                ? { amount: parseFloat(payment.amount), method: payment.method }
                : null,
        }, { preserveScroll: true });
    };

    return (
        <AppLayout
            title={`Dispense — ${rx.patient}`}
            description="Pick what leaves the shelf — FEFO batches are suggested; overrides and substitutions need reasons."
            breadcrumbs={[{ label: 'Pharmacy' }, { label: 'Queue', href: url('pharmacy') }, { label: rx.patient }]}
            actions={
                <Button asChild size="sm" variant="outline">
                    <Link href={url('pharmacy')}><ArrowLeft className="h-4 w-4" /> Back to queue</Link>
                </Button>
            }
        >
            <Section title="Prescription" description={`Signed ${formatDateTime(rx.signed_at)} by ${rx.prescriber ?? '—'} · status ${rx.status}`}>
                <div className="flex flex-wrap items-center gap-3 text-sm">
                    <span className="font-medium">{rx.patient}</span>
                    <Badge variant="outline">{rx.mrn ?? 'no MRN'}</Badge>
                    {(items.some((i) => i.allergy_conflict)) && (
                        <Badge variant="destructive"><TriangleAlert className="mr-1 h-3 w-3" />allergy conflict on a line</Badge>
                    )}
                    {(items.some((i) => i.pregnancy_flag)) && (
                        <Badge variant="warning"><TriangleAlert className="mr-1 h-3 w-3" />pregnancy caution</Badge>
                    )}
                </div>
            </Section>

            <div className="mt-6 space-y-4">
                {items.map((item, idx) => {
                    const line = lines[idx];
                    const issuable = item.batches.filter((b) => b.issuable);
                    return (
                        <Section key={item.id}
                            title={
                                <div className="flex items-center gap-2">
                                    <input type="checkbox" checked={line.checked} disabled={item.remaining <= 0}
                                        onChange={(e) => setLine(idx, { checked: e.target.checked })}
                                        className="h-4 w-4" />
                                    <span>{item.drug}</span>
                                    {item.controlled && <Badge variant="outline" className="text-[10px] text-violet-700 border-violet-300">C-8 controlled</Badge>}
                                    {item.allergy_conflict && <Badge variant="destructive" className="text-[10px]">allergy</Badge>}
                                    {item.pregnancy_flag && <Badge variant="warning" className="text-[10px]">pregnancy</Badge>}
                                </div>
                            }
                            description={`${item.dose || '—'} · prescribed ${formatNumber(item.quantity)} ${item.quantity_unit ?? ''}, dispensed ${formatNumber(item.dispensed_qty)}, remaining ${formatNumber(item.remaining)}${item.sig ? ` · ${item.sig}` : ''}`}
                        >
                            {!line.checked ? (
                                <p className="text-sm text-muted-foreground">
                                    {item.remaining <= 0 ? 'Fully dispensed already.' : 'Skipped this visit — stays on the queue.'}
                                </p>
                            ) : (
                                <div className="grid gap-4 sm:grid-cols-2">
                                    <FormField label={`Quantity to issue (max ${formatNumber(item.remaining)})`} required>
                                        <input type="number" step="any" min="0" max={item.remaining}
                                            value={line.quantity} className={inputClass}
                                            onChange={(e) => setLine(idx, { quantity: e.target.value })} />
                                    </FormField>
                                    <FormField label="Counselling note" hint="B8.8 — what the patient was told">
                                        <input value={line.counselling_note} maxLength={500} className={inputClass}
                                            placeholder="e.g. take with food, complete the course"
                                            onChange={(e) => setLine(idx, { counselling_note: e.target.value })} />
                                    </FormField>

                                    <div className="sm:col-span-2 rounded-md border p-3">
                                        <div className="mb-2 flex items-center justify-between">
                                            <span className="text-sm font-medium">Batch pick{line.substitute ? ' (substitute)' : ''}</span>
                                            <label className={cn('flex items-center gap-2 text-xs text-muted-foreground', line.substitute && 'opacity-40')}>
                                                <input type="checkbox" checked={line.manual} disabled={line.substitute}
                                                    onChange={(e) => setLine(idx, {
                                                        manual: e.target.checked,
                                                        batches: e.target.checked ? [{ batch_id: '', quantity: '' }] : [],
                                                    })} />
                                                Manual pick (overrides FEFO — needs a reason)
                                            </label>
                                        </div>
                                        {!line.manual ? (
                                            <p className="text-xs text-muted-foreground">
                                                {line.substitute
                                                    ? 'FEFO auto-pick on submit from the substitute drug’s batches.'
                                                    : 'FEFO auto-pick on submit — earliest-expiry issuable batches cover the quantity.'}
                                                {issuable.length === 0 && (
                                                    <span className="block font-medium text-red-700">
                                                        No issuable batches — receipt stock first.
                                                    </span>
                                                )}
                                            </p>
                                        ) : (
                                            <div className="space-y-2">
                                                {line.batches.map((b, bi) => (
                                                    <div key={bi} className="flex items-center gap-2">
                                                        <div className="flex-1">
                                                            <SearchableSelect value={b.batch_id}
                                                                placeholder="— batch —"
                                                                onChange={(v) => setLine(idx, {
                                                                    batches: line.batches.map((x, xi) => xi === bi ? { ...x, batch_id: v } : x),
                                                                })}
                                                                options={issuable.map((bb) => ({
                                                                    value: bb.id,
                                                                    label: `${bb.batch_no} · ${formatNumber(bb.qty)}${bb.expires_at ? ` · exp ${bb.expires_at}` : ''}`,
                                                                }))} />
                                                        </div>
                                                        <input type="number" step="any" min="0" placeholder="qty"
                                                            value={b.quantity} className={cn(inputClass, 'w-24')}
                                                            onChange={(e) => setLine(idx, {
                                                                batches: line.batches.map((x, xi) => xi === bi ? { ...x, quantity: e.target.value } : x),
                                                            })} />
                                                        <button type="button" className="text-xs text-muted-foreground underline"
                                                            onClick={() => setLine(idx, { batches: line.batches.filter((_, xi) => xi !== bi) })}>
                                                            remove
                                                        </button>
                                                    </div>
                                                ))}
                                                <Button type="button" size="sm" variant="outline"
                                                    onClick={() => setLine(idx, { batches: [...line.batches, { batch_id: '', quantity: '' }] })}>
                                                    + batch
                                                </Button>
                                                <FormField label="Override reason" required className="mt-2">
                                                    <input value={line.pick_reason} maxLength={300} className={inputClass}
                                                        placeholder="Why not FEFO? (I-2 — audited)"
                                                        onChange={(e) => setLine(idx, { pick_reason: e.target.value })} />
                                                </FormField>
                                            </div>
                                        )}
                                    </div>

                                    <div className="sm:col-span-2 rounded-md border p-3">
                                        <label className="flex items-center gap-2 text-sm font-medium">
                                            <input type="checkbox" checked={line.substitute}
                                                onChange={(e) => setLine(idx, { substitute: e.target.checked, manual: false, batches: [] })} />
                                            <Repeat2 className="h-4 w-4" /> Substitute a different drug (B8.4)
                                        </label>
                                        {line.substitute && (
                                            <div className="mt-2 grid gap-3 sm:grid-cols-2">
                                                <FormField label="Dispense instead" required>
                                                    <SearchableSelect value={line.substitute_drug_id}
                                                        placeholder="— drug —"
                                                        onChange={(v) => setLine(idx, { substitute_drug_id: v })}
                                                        options={drugOptions.filter((d) => d.value !== item.drug_id)} />
                                                </FormField>
                                                <FormField label="Substitution reason" required hint="Audited old→new; invoiced at the dispensed drug's price">
                                                    <input value={line.substitution_reason} maxLength={300} className={inputClass}
                                                        onChange={(e) => setLine(idx, { substitution_reason: e.target.value })} />
                                                </FormField>
                                            </div>
                                        )}
                                    </div>
                                </div>
                            )}
                        </Section>
                    );
                })}
            </div>

            {needsWitness && (
                <Section title={
                    <div className="flex items-center gap-2">
                        <ShieldCheck className="h-4 w-4 text-violet-700" />
                        <span>Second signature required</span>
                    </div>
                } className="mt-6" description="A controlled drug is on this dispense — a different user must countersign with their password (Z-4).">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <FormField label="Witness" required>
                            <SearchableSelect value={witness.witness_id}
                                placeholder="— user —"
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
                    ? 'This facility runs pay-first dispensing — the invoice must be covered before stock leaves.'
                    : 'Optional — attach a payment with the dispense, or leave the invoice unpaid for the cashier.'}>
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

            <div className="mt-6 flex justify-end gap-2">
                <Button asChild variant="outline"><Link href={url('pharmacy')}>Cancel</Link></Button>
                <Button onClick={submit} disabled={!valid}>
                    <Pill className="h-4 w-4" /> Dispense {activeLines.length} line{activeLines.length === 1 ? '' : 's'}
                </Button>
            </div>
        </AppLayout>
    );
}
