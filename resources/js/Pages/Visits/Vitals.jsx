import { useForm, Link } from '@inertiajs/react';
import { ArrowLeft, HeartPulse, NotebookPen, Syringe, TriangleAlert } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { VisitStatusBadge } from '@/src/components/scheduling';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { FormField } from '@/src/components/ui/forms';
import { Input, Textarea } from '@/src/components/ui/inputs';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

/** B4.1 — vitals capture: one reading set on an in-triage visit. The
 *  grid is catalog-driven (A5.9) — kinds shape the inputs (number /
 *  bp pair / text); normal ranges flag abnormal values, never block. */
export default function Vitals({ visit, patient, types, latest, readings }) {
        const { can } = usePermissions();

    // Pre-fill each input from the visit's latest reading — a nurse
    // reopening the page sees what was already captured (and edits
    // only what changed); saving always creates a new reading set.
    const form = useForm({
        readings: types.map((t) => ({
            type_id: t.id, code: t.code, value_kind: t.value_kind,
            value: latest[t.id]?.value ?? '',
            value_2: latest[t.id]?.value_2 ?? '',
            value_text: latest[t.id]?.value_text ?? '',
        })),
        note: '',
    });

    const anyPrefilled = Object.keys(latest).length > 0;
    const lastTaken = Object.values(latest).reduce((a, l) =>
        !a || (l.taken_at && l.taken_at > a) ? l.taken_at : a, null);
    const lastTaker = Object.values(latest).find((l) => l.taken_at === lastTaken)?.taken_by;

    const bmi = (() => {
        const w = form.data.readings.find((r) => r.code === 'weight');
        const h = form.data.readings.find((r) => r.code === 'height');
        const wv = parseFloat(w?.value); const hv = parseFloat(h?.value);
        return wv > 0 && hv > 0 ? (wv / ((hv / 100) ** 2)).toFixed(1) : null;
    })();

    const setRow = (typeId, field, v) => {
        form.setData('readings', form.data.readings.map((r) =>
            r.type_id === typeId ? { ...r, [field]: v } : r));
    };

    const rowFor = (t) => form.data.readings.find((r) => r.type_id === t.id)
        ?? { value: '', value_2: '', value_text: '' };

    const submit = (e) => {
        e.preventDefault();
        const readings = form.data.readings
            .filter((r) => r.value !== '' || r.value_2 !== '' || r.value_text !== '')
            .map(({ type_id, value, value_2, value_text }) => ({ type_id, value, value_2, value_text }));
        form.transform(() => ({ readings, note: form.data.note }));
        form.post(url(`visits/${visit.id}/vitals`), {
            preserveScroll: true,
            onSuccess: () => form.transform((d) => d),
        });
    };

    const outOfRange = (t, raw) => {
        const n = parseFloat(raw);
        if (raw === '' || Number.isNaN(n)) return false;
        return (t.normal_min != null && n < t.normal_min) || (t.normal_max != null && n > t.normal_max);
    };

    return (
        <AppLayout
            title="Vitals"
            description={patient ? `${patient.name} · ${patient.mrn} · ${visit.visit_number}` : visit.visit_number}
            breadcrumbs={[
                { label: 'Visits' },
                { label: 'Triage lane', href: url('visits/triage') },
                { label: 'Vitals' },
            ]}
            actions={
                <div className="flex gap-2">
                    {can('B4.3.view') && (
                        <Button asChild variant="outline" size="sm">
                            <Link href={url(`visits/${visit.id}/notes`)}>
                                <NotebookPen className="h-4 w-4" /> Notes
                            </Link>
                        </Button>
                    )}
                    {can('B4.4.view') && (
                        <Button asChild variant="outline" size="sm">
                            <Link href={url(`visits/${visit.id}/procedures`)}>
                                <Syringe className="h-4 w-4" /> Procedures
                            </Link>
                        </Button>
                    )}
                    {visit.status === 'in_consultation' ? (
                        <Button asChild variant="outline" size="sm">
                            <Link href={url(`visits/${visit.id}/consult`)}>
                                <ArrowLeft className="h-4 w-4" /> Back to chart
                            </Link>
                        </Button>
                    ) : (
                        <Button asChild variant="outline" size="sm">
                            <Link href={url('visits/triage')}>
                                <ArrowLeft className="h-4 w-4" /> Triage lane
                            </Link>
                        </Button>
                    )}
                </div>
            }
        >
            {form.errors.readings && (
                <div className="mb-4 rounded-md border border-rose-200 bg-rose-50 px-4 py-2 text-sm text-rose-700">
                    {form.errors.readings}
                </div>
            )}
            {form.errors.visit && (
                <div className="mb-4 rounded-md border border-rose-200 bg-rose-50 px-4 py-2 text-sm text-rose-700">
                    {form.errors.visit}
                </div>
            )}

            <div className="grid gap-6 lg:grid-cols-3">
                <div className="space-y-6 lg:col-span-2">
                    {/* Capture */}
                    <Section title="Record vitals" icon={HeartPulse}
                        actions={<VisitStatusBadge status={visit.status} />}>

                        {!visit.can_record ? (
                            <p className="rounded-md border border-dashed px-4 py-6 text-center text-sm text-muted-foreground">
                                Vitals are recorded while the patient is in triage or consultation —
                                this visit is {visit.status.replace('_', ' ')}.
                            </p>
                        ) : !can('B4.1.create') ? (
                            <p className="rounded-md border border-dashed px-4 py-6 text-center text-sm text-muted-foreground">
                                You can view vitals but not record them.
                            </p>
                        ) : (
                            <form onSubmit={submit} className="space-y-4">
                                {anyPrefilled && (
                                    <div className="rounded-md border border-sky-200 bg-sky-50 px-3 py-2 text-sm text-sky-800">
                                        Pre-filled from the last capture{lastTaker ? ` by ${lastTaker}` : ''}
                                        {lastTaken ? ` at ${formatDateTime(lastTaken)}` : ''} —
                                        review and correct what changed; saving records a new reading set.
                                    </div>
                                )}
                                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                    {types.map((t) => {
                                        const row = rowFor(t);
                                        const last = latest[t.id];
                                        const oor = t.value_kind === 'bp'
                                            ? outOfRange(t, row.value)
                                            : t.value_kind === 'number' && outOfRange(t, row.value);
                                        return (
                                            <div key={t.id} className="rounded-md border p-3">
                                                <div className="mb-1.5 flex items-center justify-between gap-2">
                                                    <span className="text-sm font-medium">
                                                        {t.name}
                                                        {t.unit && <span className="ml-1 text-xs text-muted-foreground">({t.unit})</span>}
                                                    </span>
                                                    {last?.display && (
                                                        <span className={cn(
                                                            'text-[11px]',
                                                            last.out_of_range ? 'text-rose-600 font-medium' : 'text-muted-foreground',
                                                        )}>
                                                            last {last.display}
                                                        </span>
                                                    )}
                                                </div>
                                                {t.value_kind === 'bp' ? (
                                                    <div className="flex items-center gap-2">
                                                        <Input type="number" step="any" placeholder="Sys"
                                                            value={row.value}
                                                            onChange={(e) => setRow(t.id, 'value', e.target.value)} />
                                                        <span className="text-muted-foreground">/</span>
                                                        <Input type="number" step="any" placeholder="Dia"
                                                            value={row.value_2}
                                                            onChange={(e) => setRow(t.id, 'value_2', e.target.value)} />
                                                        {oor && <TriangleAlert className="h-4 w-4 shrink-0 text-amber-500" />}
                                                    </div>
                                                ) : t.value_kind === 'text' ? (
                                                    <div className="flex items-center gap-2">
                                                        <Input value={row.value_text}
                                                            onChange={(e) => setRow(t.id, 'value_text', e.target.value)} />
                                                    </div>
                                                ) : (
                                                    <div className="flex items-center gap-2">
                                                        <Input type="number" step="any"
                                                            value={row.value}
                                                            onChange={(e) => setRow(t.id, 'value', e.target.value)} />
                                                        {oor && <TriangleAlert className="h-4 w-4 shrink-0 text-amber-500" />}
                                                    </div>
                                                )}
                                                {(t.normal_min != null || t.normal_max != null) && t.value_kind !== 'text' && (
                                                    <div className="mt-1 text-[11px] text-muted-foreground">
                                                        normal {t.normal_min ?? '–'}–{t.normal_max ?? '–'}{t.unit ? ` ${t.unit}` : ''}
                                                    </div>
                                                )}
                                            </div>
                                        );
                                    })}
                                </div>

                                {bmi && (
                                    <div className="rounded-md border bg-muted/30 px-3 py-2 text-sm">
                                        BMI <span className="font-semibold">{bmi}</span>
                                        <span className="ml-1 text-xs text-muted-foreground">(weight ÷ height²)</span>
                                    </div>
                                )}

                                <FormField label="Note" error={form.errors.note}>
                                    <Textarea rows={2} value={form.data.note}
                                        onChange={(e) => form.setData('note', e.target.value)}
                                        placeholder="Optional — e.g. taken sitting, left arm" />
                                </FormField>

                                <Button type="submit" disabled={form.processing}
                                    className="w-full sm:w-auto">
                                    Save readings
                                </Button>
                            </form>
                        )}
                    </Section>
                </div>

                {/* Prior readings */}
                <Section title="Earlier readings — this visit">
                    {readings.length === 0 ? (
                        <p className="rounded-md border border-dashed px-4 py-8 text-center text-sm text-muted-foreground">
                            No vitals recorded yet on this visit.
                        </p>
                    ) : (
                        <div className="space-y-3">
                            {readings.map((r) => (
                                <div key={r.id} className="rounded-md border p-3">
                                    <div className="mb-2 flex items-center justify-between gap-2">
                                        <span className="text-xs font-semibold">{formatDateTime(r.taken_at)}</span>
                                        {r.taken_by && (
                                            <span className="text-[11px] text-muted-foreground">by {r.taken_by}</span>
                                        )}
                                    </div>
                                    <div className="flex flex-wrap gap-1.5">
                                        {r.values.map((v, i) => (
                                            <Badge key={i} variant={v.out_of_range ? 'destructive' : 'secondary'}
                                                className="font-normal">
                                                {v.name} {v.display}{v.unit ? ` ${v.unit}` : ''}
                                            </Badge>
                                        ))}
                                    </div>
                                    {r.note && (
                                        <div className="mt-1.5 text-[11px] italic text-muted-foreground">{r.note}</div>
                                    )}
                                </div>
                            ))}
                        </div>
                    )}
                </Section>
            </div>
        </AppLayout>
    );
}
