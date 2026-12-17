import { usePage, useForm, Link } from '@inertiajs/react';
import { ArrowLeft, HeartPulse, NotebookPen, Syringe } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { PriorityBadge, VisitStatusBadge } from '@/src/components/scheduling';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { FormField } from '@/src/components/ui/forms';
import { Input, Textarea } from '@/src/components/ui/inputs';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const fieldClass =
    'flex h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-sm transition-colors focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-50';

const KIND_VARIANTS = { injection: 'info', dressing: 'warning', procedure: 'secondary' };
const KIND_LABELS = { injection: 'Injection', dressing: 'Dressing', procedure: 'Procedure' };

/** B4.4 — the treatment-room register: injections (drug/dose/route/
 *  site), dressings (site + detail) and small procedures on an open
 *  visit. Append-only — a wrong entry is corrected with a new one. */
export default function Procedures({ visit, patient, kinds, routes, entries }) {
    const { flash } = usePage().props;
    const { can } = usePermissions();

    const form = useForm({
        kind: 'injection',
        drug: '', dose: '', route: 'IM', site: '',
        procedure_name: '', description: '', outcome: '',
    });

    const submit = (e) => {
        e.preventDefault();
        form.post(url(`visits/${visit.id}/procedures`), {
            preserveScroll: true,
            onSuccess: () => form.reset('drug', 'dose', 'site', 'procedure_name', 'description', 'outcome'),
        });
    };

    const k = form.data.kind;

    return (
        <AppLayout
            title="Procedures"
            description={patient ? `${patient.name} · ${patient.mrn} · ${visit.visit_number}` : visit.visit_number}
            breadcrumbs={[
                { label: 'Visits' },
                { label: 'Triage lane', href: url('visits/triage') },
                { label: 'Procedures' },
            ]}
            actions={
                <div className="flex gap-2">
                    {can('B4.1.view') && (
                        <Button asChild variant="outline" size="sm">
                            <Link href={url(`visits/${visit.id}/vitals`)}>
                                <HeartPulse className="h-4 w-4" /> Vitals
                            </Link>
                        </Button>
                    )}
                    {can('B4.3.view') && (
                        <Button asChild variant="outline" size="sm">
                            <Link href={url(`visits/${visit.id}/notes`)}>
                                <NotebookPen className="h-4 w-4" /> Notes
                            </Link>
                        </Button>
                    )}
                    <Button asChild variant="outline" size="sm">
                        <Link href={url('visits/triage')}>
                            <ArrowLeft className="h-4 w-4" /> Triage lane
                        </Link>
                    </Button>
                </div>
            }
        >
            {flash?.success && (
                <div className="mb-4 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-2 text-sm text-emerald-800">
                    {flash.success}
                </div>
            )}
            {(form.errors.kind || form.errors.visit) && (
                <div className="mb-4 rounded-md border border-rose-200 bg-rose-50 px-4 py-2 text-sm text-rose-700">
                    {form.errors.kind ?? form.errors.visit}
                </div>
            )}

            <div className="grid gap-6 lg:grid-cols-3">
                {/* Record */}
                <section className="rounded-lg border bg-white p-6 shadow-sm lg:col-span-2">
                    <div className="mb-4 flex items-center justify-between">
                        <h2 className="flex items-center gap-2 text-sm font-semibold">
                            <Syringe className="h-4 w-4 text-[#0d4f43]" /> Record a procedure
                        </h2>
                        <span className="flex gap-1">
                            <PriorityBadge priority={visit.priority} />
                            <VisitStatusBadge status={visit.status} />
                        </span>
                    </div>

                    {!visit.is_open ? (
                        <p className="rounded-md border border-dashed px-4 py-6 text-center text-sm text-muted-foreground">
                            This visit is {visit.status.replace(/_/g, ' ')} — the register is closed.
                        </p>
                    ) : !can('B4.4.create') ? (
                        <p className="rounded-md border border-dashed px-4 py-6 text-center text-sm text-muted-foreground">
                            You can view the register but not record procedures.
                        </p>
                    ) : (
                        <form onSubmit={submit} className="space-y-4">
                            <div className="flex gap-2">
                                {kinds.map((kind) => (
                                    <button
                                        key={kind}
                                        type="button"
                                        onClick={() => form.setData('kind', kind)}
                                        className={
                                            k === kind
                                                ? 'rounded-md border border-teal-600 bg-teal-600 px-3 py-1.5 text-sm font-medium text-white'
                                                : 'rounded-md border bg-white px-3 py-1.5 text-sm text-muted-foreground hover:bg-muted'
                                        }
                                    >
                                        {KIND_LABELS[kind] ?? kind}
                                    </button>
                                ))}
                            </div>

                            {k === 'injection' && (
                                <>
                                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                        <FormField label="Drug" required error={form.errors.drug}>
                                            <Input value={form.data.drug}
                                                onChange={(e) => form.setData('drug', e.target.value)}
                                                placeholder="e.g. Ceftriaxone" />
                                        </FormField>
                                        <FormField label="Dose" required error={form.errors.dose}>
                                            <Input value={form.data.dose}
                                                onChange={(e) => form.setData('dose', e.target.value)}
                                                placeholder="e.g. 1g / 2ml" />
                                        </FormField>
                                    </div>
                                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                        <FormField label="Route" error={form.errors.route}>
                                            <select className={fieldClass} value={form.data.route}
                                                onChange={(e) => form.setData('route', e.target.value)}>
                                                {routes.map((r) => <option key={r} value={r}>{r}</option>)}
                                            </select>
                                        </FormField>
                                        <FormField label="Site" error={form.errors.site}>
                                            <Input value={form.data.site}
                                                onChange={(e) => form.setData('site', e.target.value)}
                                                placeholder="e.g. left deltoid" />
                                        </FormField>
                                    </div>
                                </>
                            )}

                            {k === 'dressing' && (
                                <FormField label="Site" required error={form.errors.site}>
                                    <Input value={form.data.site}
                                        onChange={(e) => form.setData('site', e.target.value)}
                                        placeholder="e.g. right forearm" />
                                </FormField>
                            )}

                            {k === 'procedure' && (
                                <FormField label="Procedure" required error={form.errors.procedure_name}>
                                    <Input value={form.data.procedure_name}
                                        onChange={(e) => form.setData('procedure_name', e.target.value)}
                                        placeholder="e.g. Nebulization, ear syringing, ECG" />
                                </FormField>
                            )}

                            {k !== 'injection' && (
                                <FormField label={k === 'dressing' ? 'Dressing detail' : 'Detail'}
                                    error={form.errors.description}>
                                    <Textarea rows={2} value={form.data.description}
                                        onChange={(e) => form.setData('description', e.target.value)}
                                        placeholder={k === 'dressing'
                                            ? 'e.g. sterile gauze + antiseptic, wound approx 3cm'
                                            : 'Optional — what was done'} />
                                </FormField>
                            )}

                            <FormField label="Outcome" error={form.errors.outcome}>
                                <Input value={form.data.outcome}
                                    onChange={(e) => form.setData('outcome', e.target.value)}
                                    placeholder="Optional — e.g. tolerated well, no reaction" />
                            </FormField>

                            <Button type="submit" disabled={form.processing} className="w-full sm:w-auto">
                                Record
                            </Button>
                        </form>
                    )}
                </section>

                {/* Register */}
                <section className="rounded-lg border bg-white p-6 shadow-sm">
                    <h2 className="mb-4 text-sm font-semibold">This visit ({entries.length})</h2>
                    {entries.length === 0 ? (
                        <p className="rounded-md border border-dashed px-4 py-8 text-center text-sm text-muted-foreground">
                            Nothing recorded yet on this visit.
                        </p>
                    ) : (
                        <div className="space-y-3">
                            {entries.map((p) => (
                                <div key={p.id} className="rounded-md border p-3">
                                    <div className="mb-1.5 flex items-center justify-between gap-2">
                                        <Badge variant={KIND_VARIANTS[p.kind] ?? 'outline'} className="font-normal">
                                            {KIND_LABELS[p.kind] ?? p.kind}
                                        </Badge>
                                        <span className="text-[11px] text-muted-foreground">
                                            {formatDateTime(p.done_at)}
                                        </span>
                                    </div>
                                    <div className="text-sm font-medium">{p.summary}</div>
                                    {p.description && (
                                        <div className="mt-0.5 text-xs text-muted-foreground">{p.description}</div>
                                    )}
                                    {p.outcome && (
                                        <div className="mt-0.5 text-xs italic text-muted-foreground">
                                            outcome: {p.outcome}
                                        </div>
                                    )}
                                    {p.done_by && (
                                        <div className="mt-1 text-[11px] text-muted-foreground">{p.done_by}</div>
                                    )}
                                </div>
                            ))}
                        </div>
                    )}
                </section>
            </div>
        </AppLayout>
    );
}
