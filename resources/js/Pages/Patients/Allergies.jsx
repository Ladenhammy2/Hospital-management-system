import { useState } from 'react';
import { Link, router, useForm, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowLeft,
    CheckCircle2,
    HeartPulse,
    Plus,
    ShieldAlert,
} from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { DataTable } from '@/src/components/data-display/data-table';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/src/components/ui/dialogs';
import { FormField } from '@/src/components/ui/forms';
import { Input, Textarea } from '@/src/components/ui/inputs';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDate, formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const SEVERITY_VARIANTS = {
    'mild': 'secondary',
    'moderate': 'warning',
    'severe': 'destructive',
    'life-threatening': 'destructive',
};

const CONDITION_VARIANTS = { active: 'info', controlled: 'secondary', resolved: 'outline' };
const CATEGORY_VARIANTS = { drug: 'destructive', food: 'warning', environment: 'info', contact: 'secondary', other: 'outline' };

const selectClass =
    'flex h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-sm transition-colors focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-50';

function Section({ title, icon: Icon, tone = 'border bg-white', children }) {
    return (
        <section className={`rounded-lg border p-6 shadow-sm ${tone}`}>
            <h2 className="mb-4 flex items-center gap-2 text-sm font-semibold">
                {Icon && <Icon className="h-4 w-4 text-teal-600" />}
                {title}
            </h2>
            {children}
        </section>
    );
}

/** B5.5 — the patient's permanent safety record: active allergies
 *  (red — these light the chart banner and the C-2 check) plus the
 *  chronic condition list. Entries resolve, never delete. */
export default function Allergies({ patient, allergies, conditions, allergenOptions, severityOptions }) {
    const { flash, errors } = usePage().props;
    const { can } = usePermissions();

    const [addingAllergy, setAddingAllergy] = useState(false);
    const [resolvingAllergy, setResolvingAllergy] = useState(null);
    const [addingCondition, setAddingCondition] = useState(false);
    const [movingCondition, setMovingCondition] = useState(null);

    const allergyForm = useForm({
        allergen_id: '', other_allergen: '', reaction: '',
        severity_id: '', noted_on: '', note: '',
    });
    const resolveForm = useForm({ note: '' });
    const conditionForm = useForm({ name: '', code: '', diagnosed_on: '', note: '' });
    const moveForm = useForm({ status: '', note: '' });

    const activeAllergies = allergies.filter((a) => a.status === 'active');
    const resolvedAllergies = allergies.filter((a) => a.status === 'resolved');
    const currentConditions = conditions.filter((c) => c.status !== 'resolved');
    const resolvedConditions = conditions.filter((c) => c.status === 'resolved');

    const submitAllergy = () =>
        allergyForm.post(url(`patients/${patient.id}/allergies`), {
            preserveScroll: true,
            onSuccess: () => { setAddingAllergy(false); allergyForm.reset(); },
        });

    const submitResolve = () =>
        resolveForm.post(url(`patients/allergies/${resolvingAllergy.id}/resolve`), {
            preserveScroll: true,
            onSuccess: () => { setResolvingAllergy(null); resolveForm.reset(); },
        });

    const submitCondition = () =>
        conditionForm.post(url(`patients/${patient.id}/conditions`), {
            preserveScroll: true,
            onSuccess: () => { setAddingCondition(false); conditionForm.reset(); },
        });

    const submitMove = () =>
        moveForm.patch(url(`patients/conditions/${movingCondition.id}/status`), {
            preserveScroll: true,
            onSuccess: () => { setMovingCondition(null); moveForm.reset(); },
        });

    const errorText = Object.values(errors ?? {}).flat().join(' ');

    const allergyColumns = [
        {
            accessorKey: 'allergen',
            header: 'Allergen',
            cell: ({ row }) => (
                <div className="flex flex-col">
                    <span className="font-medium">{row.original.allergen}</span>
                    {row.original.category && (
                        <Badge variant={CATEGORY_VARIANTS[row.original.category] ?? 'outline'} className="mt-0.5 w-fit text-[10px]">
                            {row.original.category}
                        </Badge>
                    )}
                </div>
            ),
        },
        {
            accessorKey: 'severity',
            header: 'Severity',
            cell: ({ getValue }) => getValue()
                ? <Badge variant={SEVERITY_VARIANTS[String(getValue()).toLowerCase()] ?? 'secondary'}>{getValue()}</Badge>
                : <span className="text-xs text-muted-foreground">—</span>,
        },
        { accessorKey: 'reaction', header: 'Reaction', cell: ({ getValue }) => getValue() ?? '—' },
        { accessorKey: 'noted_on', header: 'Noted', cell: ({ getValue }) => getValue() ? formatDate(getValue()) : '—' },
        { accessorKey: 'note', header: 'Note', cell: ({ getValue }) => <span className="text-xs text-muted-foreground">{getValue() ?? '—'}</span> },
        { accessorKey: 'recorded_by', header: 'By' },
        {
            id: 'actions',
            header: '',
            cell: ({ row }) => can('B5.5.edit') && (
                <Button size="sm" variant="outline" onClick={() => { setResolvingAllergy(row.original); resolveForm.setData({ note: '' }); }}>
                    <CheckCircle2 className="h-4 w-4" /> Resolve
                </Button>
            ),
        },
    ];

    const resolvedAllergyColumns = [
        { accessorKey: 'allergen', header: 'Allergen' },
        { accessorKey: 'severity', header: 'Severity', cell: ({ getValue }) => getValue() ?? '—' },
        { accessorKey: 'resolution_note', header: 'Resolution note', cell: ({ getValue }) => getValue() ?? '—' },
        {
            accessorKey: 'resolved_at',
            header: 'Resolved',
            cell: ({ row }) => `${row.original.resolved_at ? formatDateTime(row.original.resolved_at) : '—'}${row.original.resolved_by ? ` · ${row.original.resolved_by}` : ''}`,
        },
    ];

    const conditionColumns = [
        {
            accessorKey: 'name',
            header: 'Condition',
            cell: ({ row }) => (
                <div className="flex flex-col">
                    <span className="font-medium">{row.original.name}</span>
                    {row.original.code && <span className="text-[10px] font-mono text-muted-foreground">{row.original.code}</span>}
                </div>
            ),
        },
        {
            accessorKey: 'status',
            header: 'Status',
            cell: ({ getValue }) => <Badge variant={CONDITION_VARIANTS[getValue()] ?? 'outline'}>{getValue()}</Badge>,
        },
        { accessorKey: 'diagnosed_on', header: 'Diagnosed', cell: ({ getValue }) => getValue() ? formatDate(getValue()) : '—' },
        { accessorKey: 'note', header: 'Note', cell: ({ getValue }) => <span className="text-xs text-muted-foreground">{getValue() ?? '—'}</span> },
        { accessorKey: 'recorded_by', header: 'By' },
        {
            id: 'actions',
            header: '',
            cell: ({ row }) => {
                const c = row.original;
                if (!can('B5.5.edit')) return null;
                return (
                    <div className="flex gap-1.5">
                        {c.status !== 'resolved' && (
                            <Button size="sm" variant="outline" onClick={() => {
                                setMovingCondition(c);
                                moveForm.setData({
                                    status: c.status === 'active' ? 'controlled' : 'active',
                                    note: '',
                                });
                            }}>
                                {c.status === 'active' ? 'Mark controlled' : 'Reactivate'}
                            </Button>
                        )}
                        <Button size="sm" variant="outline" onClick={() => {
                            setMovingCondition(c);
                            moveForm.setData({ status: 'resolved', note: '' });
                        }}>
                            <CheckCircle2 className="h-4 w-4" /> Resolve
                        </Button>
                    </div>
                );
            },
        },
    ];

    const resolvedConditionColumns = [
        { accessorKey: 'name', header: 'Condition' },
        { accessorKey: 'resolution_note', header: 'Resolution note', cell: ({ getValue }) => getValue() ?? '—' },
        {
            accessorKey: 'resolved_at',
            header: 'Resolved',
            cell: ({ row }) => `${row.original.resolved_at ? formatDateTime(row.original.resolved_at) : '—'}${row.original.resolved_by ? ` · ${row.original.resolved_by}` : ''}`,
        },
    ];

    return (
        <AppLayout
            title="Allergies & conditions"
            description={`${patient.name} · ${patient.mrn}${patient.age ? ` · ${patient.age}` : ''}`}
            breadcrumbs={[
                { label: 'Patients', href: url('patients') },
                { label: patient.name, href: url(`patients/${patient.id}`) },
                { label: 'Allergies & conditions' },
            ]}
            actions={
                <Button variant="outline" size="sm" asChild>
                    <Link href={url(`patients/${patient.id}`)}><ArrowLeft className="h-4 w-4" /> Profile</Link>
                </Button>
            }
        >
            {flash?.success && (
                <div className="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                    {flash.success}
                </div>
            )}
            {errorText && (
                <div className="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                    {errorText}
                </div>
            )}

            {/* The strip every clinical surface warns with. */}
            <div className={`mb-6 rounded-lg border px-4 py-3 text-sm ${activeAllergies.length > 0 ? 'border-red-300 bg-red-50 text-red-800' : 'border-slate-200 bg-slate-50 text-muted-foreground'}`}>
                <div className="flex items-start gap-2">
                    <ShieldAlert className="mt-0.5 h-4 w-4 shrink-0" />
                    {activeAllergies.length > 0 ? (
                        <span>
                            <strong>{activeAllergies.length} active allerg{activeAllergies.length === 1 ? 'y' : 'ies'}:</strong>{' '}
                            {activeAllergies.map((a) => `${a.allergen}${a.severity ? ` (${a.severity})` : ''}`).join(' · ')}
                        </span>
                    ) : (
                        <span>No allergy history recorded for this patient.</span>
                    )}
                </div>
            </div>

            <div className="space-y-6">
                <Section
                    title={`Active allergies (${activeAllergies.length})`}
                    icon={AlertTriangle}
                >
                    <div className="mb-3 flex justify-end">
                        {can('B5.5.create') && (
                            <Button size="sm" onClick={() => setAddingAllergy(true)}>
                                <Plus className="h-4 w-4" /> Record allergy
                            </Button>
                        )}
                    </div>
                    <DataTable columns={allergyColumns} data={activeAllergies} searchPlaceholder="Search allergies…" />
                </Section>

                {resolvedAllergies.length > 0 && (
                    <Section title={`Resolved allergies (${resolvedAllergies.length})`}>
                        <DataTable columns={resolvedAllergyColumns} data={resolvedAllergies} pageSize={5} />
                    </Section>
                )}

                <Section title={`Chronic conditions (${currentConditions.length})`} icon={HeartPulse}>
                    <div className="mb-3 flex justify-end">
                        {can('B5.5.create') && (
                            <Button size="sm" variant="outline" onClick={() => setAddingCondition(true)}>
                                <Plus className="h-4 w-4" /> Record condition
                            </Button>
                        )}
                    </div>
                    <DataTable columns={conditionColumns} data={currentConditions} searchPlaceholder="Search conditions…" />
                </Section>

                {resolvedConditions.length > 0 && (
                    <Section title={`Resolved conditions (${resolvedConditions.length})`}>
                        <DataTable columns={resolvedConditionColumns} data={resolvedConditions} pageSize={5} />
                    </Section>
                )}
            </div>

            {/* Record allergy */}
            <Dialog open={addingAllergy} onOpenChange={(open) => !open && setAddingAllergy(false)}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Record allergy — {patient.name}</DialogTitle>
                        <DialogDescription>
                            Lands on the permanent list — it warns on every chart and gates prescriptions.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-4 py-2">
                        <FormField label="Allergen" error={errors?.allergen_id}>
                            <select
                                className={selectClass}
                                value={allergyForm.data.allergen_id}
                                onChange={(e) => allergyForm.setData('allergen_id', e.target.value)}
                            >
                                <option value="">— Other (free text below) —</option>
                                {allergenOptions.map((a) => (
                                    <option key={a.id} value={a.id}>{a.name} · {a.category}</option>
                                ))}
                            </select>
                        </FormField>
                        {!allergyForm.data.allergen_id && (
                            <FormField label="Other allergen" required error={errors?.other_allergen}>
                                <Input
                                    value={allergyForm.data.other_allergen}
                                    onChange={(e) => allergyForm.setData('other_allergen', e.target.value)}
                                    placeholder="Substance not in the catalogue"
                                />
                            </FormField>
                        )}
                        <div className="grid grid-cols-2 gap-4">
                            <FormField label="Severity" error={errors?.severity_id}>
                                <select
                                    className={selectClass}
                                    value={allergyForm.data.severity_id}
                                    onChange={(e) => allergyForm.setData('severity_id', e.target.value)}
                                >
                                    <option value="">Unknown</option>
                                    {severityOptions.map((s) => (
                                        <option key={s.id} value={s.id}>{s.name}</option>
                                    ))}
                                </select>
                            </FormField>
                            <FormField label="First noted" error={errors?.noted_on}>
                                <Input
                                    type="date"
                                    value={allergyForm.data.noted_on}
                                    onChange={(e) => allergyForm.setData('noted_on', e.target.value)}
                                />
                            </FormField>
                        </div>
                        <FormField label="Reaction" error={errors?.reaction}>
                            <Input
                                value={allergyForm.data.reaction}
                                onChange={(e) => allergyForm.setData('reaction', e.target.value)}
                                placeholder="e.g. anaphylaxis, rash, hives"
                            />
                        </FormField>
                        <FormField label="Note" error={errors?.note}>
                            <Textarea
                                value={allergyForm.data.note}
                                onChange={(e) => allergyForm.setData('note', e.target.value)}
                                rows={2}
                            />
                        </FormField>
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setAddingAllergy(false)}>Cancel</Button>
                        <Button onClick={submitAllergy} disabled={allergyForm.processing}>Record allergy</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Resolve allergy */}
            <Dialog open={Boolean(resolvingAllergy)} onOpenChange={(open) => !open && setResolvingAllergy(null)}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Resolve {resolvingAllergy?.allergen}</DialogTitle>
                        <DialogDescription>
                            Moves the allergy to resolved — it stays on the record, it stops warning.
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Resolution note" error={errors?.note}>
                        <Textarea
                            value={resolveForm.data.note}
                            onChange={(e) => resolveForm.setData('note', e.target.value)}
                            rows={2}
                            placeholder="Outgrown / ruled out / entered in error…"
                        />
                    </FormField>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setResolvingAllergy(null)}>Cancel</Button>
                        <Button onClick={submitResolve} disabled={resolveForm.processing}>Resolve</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Record condition */}
            <Dialog open={addingCondition} onOpenChange={(open) => !open && setAddingCondition(false)}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Record chronic condition — {patient.name}</DialogTitle>
                        <DialogDescription>
                            Long-term conditions surface on every chart (hypertension, diabetes, asthma…).
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-4 py-2">
                        <FormField label="Condition" required error={errors?.name}>
                            <Input
                                value={conditionForm.data.name}
                                onChange={(e) => conditionForm.setData('name', e.target.value)}
                                placeholder="e.g. Hypertension"
                            />
                        </FormField>
                        <div className="grid grid-cols-2 gap-4">
                            <FormField label="ICD code" error={errors?.code}>
                                <Input
                                    value={conditionForm.data.code}
                                    onChange={(e) => conditionForm.setData('code', e.target.value)}
                                    placeholder="I10"
                                />
                            </FormField>
                            <FormField label="Diagnosed on" error={errors?.diagnosed_on}>
                                <Input
                                    type="date"
                                    value={conditionForm.data.diagnosed_on}
                                    onChange={(e) => conditionForm.setData('diagnosed_on', e.target.value)}
                                />
                            </FormField>
                        </div>
                        <FormField label="Note" error={errors?.note}>
                            <Textarea
                                value={conditionForm.data.note}
                                onChange={(e) => conditionForm.setData('note', e.target.value)}
                                rows={2}
                            />
                        </FormField>
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setAddingCondition(false)}>Cancel</Button>
                        <Button onClick={submitCondition} disabled={conditionForm.processing}>Record condition</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Move condition */}
            <Dialog open={Boolean(movingCondition)} onOpenChange={(open) => !open && setMovingCondition(null)}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            {movingCondition?.name} → {moveForm.data.status}
                        </DialogTitle>
                        <DialogDescription>
                            {moveForm.data.status === 'resolved'
                                ? 'Resolved stays on the record — it stops surfacing as current.'
                                : 'Update the condition\'s status.'}
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Note" error={errors?.note}>
                        <Textarea
                            value={moveForm.data.note}
                            onChange={(e) => moveForm.setData('note', e.target.value)}
                            rows={2}
                        />
                    </FormField>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setMovingCondition(null)}>Cancel</Button>
                        <Button onClick={submitMove} disabled={moveForm.processing}>
                            Move to {moveForm.data.status}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
