import { usePage, useForm, Link } from '@inertiajs/react';
import { ArrowLeft, HeartPulse, NotebookPen, Syringe } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { PriorityBadge, VisitStatusBadge } from '@/src/components/scheduling';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { FormField } from '@/src/components/ui/forms';
import { Textarea } from '@/src/components/ui/inputs';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const selectClass =
    'flex h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-sm transition-colors focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-50';

const CATEGORY_VARIANTS = {
    observation: 'info',
    patient_statement: 'secondary',
    intervention: 'warning',
    handover: 'outline',
    other: 'outline',
};

const categoryLabel = (c) => (c || '').replace(/_/g, ' ');

/** B4.3 — nursing notes: the append-only running narrative on a
 *  visit. Entries are timestamped + authored and never edited — a
 *  correction is written as a new note so the trail stays honest. */
export default function NursingNotes({ visit, patient, categories, notes }) {
    const { flash } = usePage().props;
    const { can } = usePermissions();

    const form = useForm({ category: 'observation', note: '' });

    const submit = (e) => {
        e.preventDefault();
        form.post(url(`visits/${visit.id}/notes`), {
            preserveScroll: true,
            onSuccess: () => form.reset('note'),
        });
    };

    return (
        <AppLayout
            title="Nursing notes"
            description={patient ? `${patient.name} · ${patient.mrn} · ${visit.visit_number}` : visit.visit_number}
            breadcrumbs={[
                { label: 'Visits' },
                { label: 'Triage lane', href: url('visits/triage') },
                { label: 'Nursing notes' },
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
                    {can('B4.4.view') && (
                        <Button asChild variant="outline" size="sm">
                            <Link href={url(`visits/${visit.id}/procedures`)}>
                                <Syringe className="h-4 w-4" /> Procedures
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

            <div className="grid gap-6 lg:grid-cols-3">
                {/* New note */}
                <section className="rounded-lg border bg-white p-6 shadow-sm lg:col-span-2">
                    <div className="mb-4 flex items-center justify-between">
                        <h2 className="flex items-center gap-2 text-sm font-semibold">
                            <NotebookPen className="h-4 w-4 text-[#0d4f43]" /> Add a note
                        </h2>
                        <span className="flex gap-1">
                            <PriorityBadge priority={visit.priority} />
                            <VisitStatusBadge status={visit.status} />
                        </span>
                    </div>

                    {!visit.is_open ? (
                        <p className="rounded-md border border-dashed px-4 py-6 text-center text-sm text-muted-foreground">
                            This visit is {visit.status.replace(/_/g, ' ')} — the narrative is closed.
                        </p>
                    ) : !can('B4.3.create') ? (
                        <p className="rounded-md border border-dashed px-4 py-6 text-center text-sm text-muted-foreground">
                            You can read notes but not add them.
                        </p>
                    ) : (
                        <form onSubmit={submit} className="space-y-4">
                            <FormField label="Category" required error={form.errors.category}>
                                <select
                                    className={selectClass}
                                    value={form.data.category}
                                    onChange={(e) => form.setData('category', e.target.value)}
                                >
                                    {categories.map((c) => (
                                        <option key={c} value={c}>{categoryLabel(c)}</option>
                                    ))}
                                </select>
                            </FormField>
                            <FormField label="Note" required error={form.errors.note}>
                                <Textarea
                                    rows={4}
                                    value={form.data.note}
                                    onChange={(e) => form.setData('note', e.target.value)}
                                    placeholder="e.g. Patient restless, refused temperature — will retry after medication"
                                />
                            </FormField>
                            <Button type="submit" disabled={form.processing || !form.data.note.trim()}
                                className="w-full sm:w-auto">
                                Add note
                            </Button>
                            <p className="text-xs text-muted-foreground">
                                Notes can't be edited or deleted — a correction is written as a new note.
                            </p>
                        </form>
                    )}
                </section>

                {/* Timeline */}
                <section className="rounded-lg border bg-white p-6 shadow-sm">
                    <h2 className="mb-4 text-sm font-semibold">
                        This visit ({notes.length})
                    </h2>
                    {notes.length === 0 ? (
                        <p className="rounded-md border border-dashed px-4 py-8 text-center text-sm text-muted-foreground">
                            No nursing notes yet on this visit.
                        </p>
                    ) : (
                        <div className="space-y-3">
                            {notes.map((n) => (
                                <div key={n.id} className="rounded-md border p-3">
                                    <div className="mb-1.5 flex items-center justify-between gap-2">
                                        <Badge variant={CATEGORY_VARIANTS[n.category] ?? 'outline'}
                                            className="font-normal">
                                            {categoryLabel(n.category)}
                                        </Badge>
                                        <span className="text-[11px] text-muted-foreground">
                                            {formatDateTime(n.created_at)}
                                        </span>
                                    </div>
                                    <div className="text-sm">{n.note}</div>
                                    {n.author && (
                                        <div className="mt-1 text-[11px] text-muted-foreground">
                                            {n.author}
                                        </div>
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
