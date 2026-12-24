import { router } from '@inertiajs/react';
import { useState } from 'react';
import { Ban, BellRing, CheckCircle2, Plus, Syringe } from 'lucide-react';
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
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDate } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const inputClass = 'h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm';

/** B5.15 — the vaccination card: catalogue × dose cells. Posted doses
 *  stamp date + vaccinator; doses beyond schedule flag catch-up; a
 *  due list surfaces overdue courses. Corrections void + re-record —
 *  the record is append-only (D-7). */
export default function Vaccinations({ patient, card, due }) {
    const { can } = usePermissions();
    const [recording, setRecording] = useState(null);   // card row | null
    const [voiding, setVoiding] = useState(null);       // dose row | null
    const [form, setForm] = useState({});
    const [errors, setErrors] = useState({});
    const [saving, setSaving] = useState(false);

    const openRecord = (row) => {
        setRecording(row);
        setForm({
            vaccine_id: row.vaccine_id,
            dose_no: row.next_dose_no,
            administered_at: new Date().toISOString().slice(0, 10),
            vaccinator: '', lot: '', site: row.site ?? '', adverse_note: '',
        });
        setErrors({});
    };

    const submitRecord = () => {
        setSaving(true);
        router.post(url(`patients/${patient.id}/vaccinations`), form, {
            preserveScroll: true,
            onError: (e) => setErrors(e),
            onSuccess: () => setRecording(null),
            onFinish: () => setSaving(false),
        });
    };

    const submitVoid = () => {
        setSaving(true);
        router.post(url(`patients/${patient.id}/vaccinations/${voiding.id}/void`), { reason: form.reason }, {
            preserveScroll: true,
            onError: (e) => setErrors(e),
            onSuccess: () => { setVoiding(null); setForm({}); },
            onFinish: () => setSaving(false),
        });
    };

    return (
        <AppLayout
            title="Vaccination card"
            description={`B5.15 — ${patient.name} · ${patient.mrn} · ${patient.age} · ${patient.sex ?? ''}`}
            breadcrumbs={[{ label: 'Patients', href: url('patients') }, { label: patient.mrn, href: url(`patients/${patient.id}`) }, { label: 'Vaccinations' }]}
        >
            {due.length > 0 && (
                <Alert variant="warning" className="mb-4">
                    <div className="flex items-start gap-2">
                        <BellRing className="mt-0.5 h-4 w-4 shrink-0" />
                        <div>
                            <p className="font-medium">Doses due</p>
                            <ul className="mt-1 text-sm">
                                {due.map((d, i) => (
                                    <li key={i}>{d.vaccine} — dose {d.dose_no} was due {formatDate(d.due_at)}</li>
                                ))}
                            </ul>
                        </div>
                    </div>
                </Alert>
            )}

            <div className="space-y-3">
                {card.map((row) => (
                    <Section
                        key={row.vaccine_id}
                        title={row.name}
                        description={`${row.schedule} dose${row.schedule > 1 ? 's' : ''} in course${row.target_group ? ` · ${row.target_group}` : ''}${row.route ? ` · ${row.route}` : ''}`}
                        actions={
                            <div className="flex items-center gap-2">
                                {row.complete && <Badge variant="success"><CheckCircle2 className="mr-1 h-3 w-3" />Complete</Badge>}
                                {!row.complete && row.next_due_at && (
                                    <Badge variant={row.next_due_at <= new Date().toISOString().slice(0, 10) ? 'destructive' : 'secondary'}>
                                        Next due {formatDate(row.next_due_at)}
                                    </Badge>
                                )}
                                {can('B5.15.create') && (
                                    <Button size="sm" variant="outline" onClick={() => openRecord(row)}>
                                        <Plus className="h-4 w-4" /> Record dose {row.next_dose_no}
                                    </Button>
                                )}
                            </div>
                        }
                    >
                        {row.given.length === 0 && row.voided.length === 0 ? (
                            <EmptyState icon={Syringe} title="No doses recorded"
                                description="Nothing on record — record the first dose or an external one." />
                        ) : (
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="border-b text-left text-xs text-muted-foreground">
                                        <th className="py-2">Dose</th>
                                        <th className="py-2">Given</th>
                                        <th className="py-2">Vaccinator</th>
                                        <th className="py-2">Lot</th>
                                        <th className="py-2">Site</th>
                                        <th className="py-2">Visit</th>
                                        <th className="py-2">Notes</th>
                                        <th className="py-2 text-right"></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {row.given.map((d) => (
                                        <tr key={d.id} className="border-b last:border-0">
                                            <td className="py-2 font-medium">
                                                #{d.dose_no}
                                                {d.catch_up && <Badge className="ml-2" variant="warning">catch-up</Badge>}
                                            </td>
                                            <td className="py-2">{formatDate(d.administered_at)}</td>
                                            <td className="py-2 text-xs">{d.vaccinator ?? '—'}</td>
                                            <td className="py-2 font-mono text-xs">{d.lot ?? '—'}</td>
                                            <td className="py-2 text-xs">{d.site ?? '—'}</td>
                                            <td className="py-2 font-mono text-xs">{d.visit ?? '—'}</td>
                                            <td className="py-2 text-xs text-muted-foreground">{d.adverse_note ?? '—'}</td>
                                            <td className="py-2 text-right">
                                                {can('B5.15.void') && (
                                                    <Button size="sm" variant="ghost"
                                                        onClick={() => { setVoiding(d); setForm({ reason: '' }); setErrors({}); }}>
                                                        <Ban className="h-4 w-4 text-red-600" />
                                                    </Button>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                    {row.voided.map((d) => (
                                        <tr key={d.id} className="border-b last:border-0 opacity-60">
                                            <td className="py-2">#{d.dose_no} <Badge variant="destructive">voided</Badge></td>
                                            <td className="py-2 line-through">{formatDate(d.administered_at)}</td>
                                            <td className="py-2 text-xs" colSpan={4}>Voided by {d.voided_by} — {d.void_reason}</td>
                                            <td className="py-2"></td>
                                            <td className="py-2"></td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        )}
                    </Section>
                ))}
            </div>

            {/* Record dose */}
            <Dialog open={Boolean(recording)} onOpenChange={(o) => !o && setRecording(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{recording ? `Record ${recording.name} — dose ${recording.next_dose_no}` : ''}</DialogTitle>
                        <DialogDescription>Posted doses are immutable — a wrong entry is voided, then re-recorded.</DialogDescription>
                    </DialogHeader>
                    <div className="grid grid-cols-2 gap-3">
                        <FormField label="Dose number" error={errors.dose_no}>
                            <input type="number" min="1" max="10" className={inputClass}
                                value={form.dose_no ?? ''} onChange={(e) => setForm((f) => ({ ...f, dose_no: e.target.value }))} />
                        </FormField>
                        <FormField label="Date given" error={errors.administered_at}>
                            <input type="date" className={inputClass}
                                value={form.administered_at ?? ''} onChange={(e) => setForm((f) => ({ ...f, administered_at: e.target.value }))} />
                        </FormField>
                        <FormField label="Vaccinator" error={errors.vaccinator}>
                            <input className={inputClass} placeholder="who administered (external records)"
                                value={form.vaccinator ?? ''} onChange={(e) => setForm((f) => ({ ...f, vaccinator: e.target.value }))} />
                        </FormField>
                        <FormField label="Lot / batch" error={errors.lot}>
                            <input className={inputClass}
                                value={form.lot ?? ''} onChange={(e) => setForm((f) => ({ ...f, lot: e.target.value }))} />
                        </FormField>
                        <FormField label="Site" error={errors.site}>
                            <input className={inputClass} value={form.site ?? ''}
                                onChange={(e) => setForm((f) => ({ ...f, site: e.target.value }))} />
                        </FormField>
                    </div>
                    <FormField label="Adverse reaction note" error={errors.adverse_note}>
                        <textarea rows={2} className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm"
                            value={form.adverse_note ?? ''} onChange={(e) => setForm((f) => ({ ...f, adverse_note: e.target.value }))} />
                    </FormField>
                    <p className="text-xs text-muted-foreground">
                        Recording a dose beyond the {recording?.schedule}-dose schedule marks it catch-up automatically.
                    </p>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setRecording(null)}>Cancel</Button>
                        <Button onClick={submitRecord} disabled={saving || !form.administered_at}>Record dose</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Void dose */}
            <Dialog open={Boolean(voiding)} onOpenChange={(o) => !o && setVoiding(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Void this dose?</DialogTitle>
                        <DialogDescription>
                            Dose #{voiding?.dose_no} given {voiding && formatDate(voiding.administered_at)} will be marked void —
                            the row stays on record; re-record the corrected dose after.
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Void reason" required error={errors.reason}>
                        <textarea rows={2} className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm"
                            value={form.reason ?? ''} onChange={(e) => setForm((f) => ({ ...f, reason: e.target.value }))} />
                    </FormField>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setVoiding(null)}>Cancel</Button>
                        <Button variant="destructive" onClick={submitVoid} disabled={saving || !form.reason?.trim()}>Void dose</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
