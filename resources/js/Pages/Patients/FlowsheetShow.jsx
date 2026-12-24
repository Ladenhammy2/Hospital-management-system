import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { ArrowLeft, Lock, Plus } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import {
    Dialog, DialogContent, DialogDescription, DialogFooter,
    DialogHeader, DialogTitle,
} from '@/src/components/ui/dialogs';
import { Alert, EmptyState } from '@/src/components/ui/feedback';
import { FormField } from '@/src/components/ui/forms';
import {
    CartesianGrid, Line, LineChart, ResponsiveContainer, Tooltip, XAxis, YAxis,
} from 'recharts';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDate, formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const inputClass = 'h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm';

/** B5.14 — one flowsheet's grid: vital types × capture sessions.
 *  Record rides the B4.1 vitals contract — a live visit (triage or
 *  consultation) must exist for the patient. Closing is terminal. */
export default function FlowsheetShow({ patient, flowsheet, anchors, types, columns, cells, chart, has_live_visit }) {
    const { can } = usePermissions();
    const [recording, setRecording] = useState(false);
    const [closing, setClosing] = useState(false);
    const [form, setForm] = useState({});
    const [errors, setErrors] = useState({});
    const [saving, setSaving] = useState(false);
    const active = flowsheet.status === 'active';

    const openRecord = () => {
        setRecording(true);
        setForm({ note: '', values: {} }); // values: {type_id: {value, value_2}}
        setErrors({});
    };

    const setVal = (tid, field, v) => setForm((f) => ({
        ...f, values: { ...f.values, [tid]: { ...(f.values?.[tid] ?? {}), [field]: v } },
    }));

    const submitRecord = () => {
        const readings = types
            .map((t) => {
                const v = form.values?.[t.id] ?? {};
                return { type_id: t.id, value: v.value ?? null, value_2: v.value_2 ?? null, value_text: v.value_text ?? null };
            })
            .filter((r) => r.value !== null && String(r.value).trim() !== '');
        setSaving(true);
        router.post(url(`patients/${patient.id}/flowsheets/${flowsheet.id}/record`),
            { readings, note: form.note || null }, {
                preserveScroll: true,
                onError: (e) => setErrors(e),
                onSuccess: () => setRecording(false),
                onFinish: () => setSaving(false),
            });
    };

    const submitClose = () => {
        setSaving(true);
        router.post(url(`patients/${patient.id}/flowsheets/${flowsheet.id}/close`), { reason: form.reason }, {
            preserveScroll: true,
            onError: (e) => setErrors(e),
            onSuccess: () => { setClosing(false); setForm({}); },
            onFinish: () => setSaving(false),
        });
    };

    return (
        <AppLayout
            title={`${flowsheet.kind_label} flowsheet`}
            description={`B5.14 — ${patient.name} · ${patient.mrn} · ${patient.age_label}`}
            breadcrumbs={[{ label: 'Patients', href: url('patients') }, { label: patient.mrn, href: url(`patients/${patient.id}`) }, { label: 'Flowsheets', href: url(`patients/${patient.id}/flowsheets`) }, { label: flowsheet.title }]}
            actions={
                <div className="flex items-center gap-2">
                    <Button variant="outline" size="sm" asChild>
                        <Link href={url(`patients/${patient.id}/flowsheets`)}><ArrowLeft className="h-4 w-4" /> All flowsheets</Link>
                    </Button>
                    {can('B5.14.create') && active && (
                        <Button size="sm" onClick={openRecord} disabled={!has_live_visit}
                            title={has_live_visit ? '' : 'The patient needs a live visit (triage or consultation) to record'}>
                            <Plus className="h-4 w-4" /> Record
                        </Button>
                    )}
                    {can('B5.14.edit') && active && (
                        <Button size="sm" variant="destructive" onClick={() => { setClosing(true); setForm({ reason: '' }); setErrors({}); }}>
                            <Lock className="h-4 w-4" /> Close
                        </Button>
                    )}
                </div>
            }
        >
            <div className="mb-4 flex flex-wrap items-center gap-2">
                <Badge variant={active ? 'success' : 'secondary'}>{flowsheet.status}</Badge>
                <span className="text-sm text-muted-foreground">
                    Opened {formatDate(flowsheet.opened_at)} by {flowsheet.opened_by ?? '—'}
                    {flowsheet.closed_at && ` · closed ${formatDate(flowsheet.closed_at)} by ${flowsheet.closed_by ?? '—'}`}
                </span>
                {flowsheet.close_reason && <span className="text-sm text-muted-foreground">· {flowsheet.close_reason}</span>}
            </div>

            {/* ANC anchors */}
            {flowsheet.kind === 'anc' && (
                <Section title="Pregnancy anchors" className="mb-4">
                    <div className="flex flex-wrap gap-x-8 gap-y-1 text-sm">
                        <span><span className="text-muted-foreground">LMP:</span> {formatDate(anchors.lmp)}</span>
                        <span><span className="text-muted-foreground">EDD:</span> {formatDate(anchors.edd)}</span>
                        <span><span className="text-muted-foreground">Gestation:</span> {anchors.gestation_weeks} wks</span>
                        {(anchors.gravida != null || anchors.para != null) && (
                            <span><span className="text-muted-foreground">G/P:</span> G{anchors.gravida ?? '—'} P{anchors.para ?? '—'}</span>
                        )}
                    </div>
                    {anchors.contacts?.length > 0 && (
                        <div className="mt-3 flex flex-wrap gap-2">
                            {anchors.contacts.map((c) => (
                                <Badge key={c.week}
                                    variant={c.covered ? 'success' : (c.past ? 'destructive' : 'secondary')}
                                    title={`Due ${formatDate(c.due_at)}`}>
                                    wk {c.week} {c.covered ? '✓' : c.past ? '· missed' : ''}
                                </Badge>
                            ))}
                        </div>
                    )}
                </Section>
            )}

            {/* Chronic anchor */}
            {flowsheet.kind === 'chronic' && anchors.diagnosis && (
                <div className="mb-4 text-sm">
                    <span className="text-muted-foreground">Linked diagnosis:</span> {anchors.diagnosis}
                </div>
            )}

            {active && !has_live_visit && (
                <Alert variant="warning" className="mb-4">
                    No live visit — capture a session when the patient is in triage or consultation (B4.1).
                </Alert>
            )}

            {/* Trend chart — numeric series with ≥2 points */}
            {chart.length > 0 && (
                <Section title="Trend" className="mb-4">
                    <ResponsiveContainer width="100%" height={220}>
                        <LineChart data={chart[0].points} margin={{ left: -18, right: 8 }}>
                            <CartesianGrid strokeDasharray="3 3" vertical={false} />
                            <XAxis dataKey="date" tick={{ fontSize: 11 }} />
                            <YAxis tick={{ fontSize: 11 }} width={40} />
                            <Tooltip />
                            <Line type="monotone" dataKey="value" name={chart[0].name}
                                stroke="var(--color-primary, #0d9488)" strokeWidth={2} dot={{ r: 3 }} />
                        </LineChart>
                    </ResponsiveContainer>
                    {chart.length > 1 && (
                        <p className="mt-1 text-xs text-muted-foreground">Showing {chart[0].name} — {chart.length - 1} more series in the grid.</p>
                    )}
                </Section>
            )}

            {/* The grid */}
            <Section title="Readings" description="Each column is one capture session on a visit.">
                {columns.length === 0 ? (
                    <EmptyState title="No readings yet"
                        description="Record a session during a live visit — or attach the flowsheet on the triage vitals form." />
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b text-left text-xs text-muted-foreground">
                                    <th className="py-2 pr-4">Observation</th>
                                    {columns.map((c) => (
                                        <th key={c.id} className="px-3 py-2 text-center font-normal">
                                            <div>{formatDateTime(c.taken_at)}</div>
                                            <div className="text-[11px]">{c.taken_by ?? ''}{c.visit ? ` · ${c.visit}` : ''}</div>
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {types.map((t) => (
                                    <tr key={t.id} className="border-b last:border-0">
                                        <td className="py-2 pr-4">
                                            <span className="font-medium">{t.name}</span>
                                            {t.unit && <span className="ml-1 text-xs text-muted-foreground">({t.unit})</span>}
                                        </td>
                                        {columns.map((c) => {
                                            const cell = cells[t.id]?.[c.id];
                                            return (
                                                <td key={c.id} className="px-3 py-2 text-center">
                                                    {cell ? (
                                                        <span className={cell.out_of_range ? 'font-semibold text-red-600' : ''}>
                                                            {cell.display}
                                                        </span>
                                                    ) : <span className="text-muted-foreground">—</span>}
                                                </td>
                                            );
                                        })}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </Section>

            {/* Record session */}
            <Dialog open={recording} onOpenChange={(o) => !o && setRecording(false)}>
                <DialogContent className="max-w-2xl">
                    <DialogHeader>
                        <DialogTitle>Record readings — {flowsheet.title}</DialogTitle>
                        <DialogDescription>
                            One capture session on the patient's live visit — the reading also joins this flowsheet.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid grid-cols-2 gap-3">
                        {types.map((t) => (
                            <div key={t.id} className="rounded-md border p-3">
                                <p className="mb-1 text-sm font-medium">{t.name}{t.unit ? ` (${t.unit})` : ''}</p>
                                {t.value_kind === 'bp' ? (
                                    <div className="flex items-center gap-2">
                                        <input className={inputClass} placeholder="sys"
                                            value={form.values?.[t.id]?.value ?? ''} onChange={(e) => setVal(t.id, 'value', e.target.value)} />
                                        <span className="text-muted-foreground">/</span>
                                        <input className={inputClass} placeholder="dia"
                                            value={form.values?.[t.id]?.value_2 ?? ''} onChange={(e) => setVal(t.id, 'value_2', e.target.value)} />
                                    </div>
                                ) : t.value_kind === 'text' ? (
                                    <input className={inputClass}
                                        value={form.values?.[t.id]?.value_text ?? ''} onChange={(e) => setVal(t.id, 'value_text', e.target.value)} />
                                ) : (
                                    <input className={inputClass} type="number" step="any"
                                        value={form.values?.[t.id]?.value ?? ''} onChange={(e) => setVal(t.id, 'value', e.target.value)} />
                                )}
                            </div>
                        ))}
                    </div>
                    <FormField label="Session note" error={errors.note}>
                        <input className={inputClass} value={form.note ?? ''}
                            onChange={(e) => setForm((f) => ({ ...f, note: e.target.value }))} />
                    </FormField>
                    {errors.readings && <p className="text-sm text-red-600">{errors.readings}</p>}
                    {errors.visit && <p className="text-sm text-red-600">{errors.visit}</p>}
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setRecording(false)}>Cancel</Button>
                        <Button onClick={submitRecord} disabled={saving}>Record session</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Close */}
            <Dialog open={closing} onOpenChange={(o) => !o && setClosing(false)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Close this flowsheet?</DialogTitle>
                        <DialogDescription>
                            Closing is terminal — the readings stay on record but no new sessions can join.
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Close reason" required error={errors.reason}>
                        <textarea rows={2} className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm"
                            placeholder="e.g. pregnancy delivered, course completed, transferred out"
                            value={form.reason ?? ''} onChange={(e) => setForm((f) => ({ ...f, reason: e.target.value }))} />
                    </FormField>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setClosing(false)}>Cancel</Button>
                        <Button variant="destructive" onClick={submitClose} disabled={saving || !form.reason?.trim()}>Close flowsheet</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
