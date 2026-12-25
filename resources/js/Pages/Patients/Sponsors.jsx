import { useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import { Building2, Pencil, ShieldCheck, Star, Trash2 } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { Badge } from '@/src/components/ui/badges';
import { ActionButton, Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/src/components/ui/dialogs';
import { FormField } from '@/src/components/ui/forms';
import { Checkbox, DatePicker, Input } from '@/src/components/ui/inputs';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatCurrency, formatDate, formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';




const emptyLink = {
    sponsor_id: '', insurance_plan_id: '', member_no: '', policy_no: '', valid_from: '',
    valid_to: '', coverage_limit: '', copay_pct: '', covers_categories: [],
    is_primary: false, notes: '',
};

/** B1.8 — patient ↔ sponsor coverage links. A "current" link satisfies
 *  sponsor-gated categories (B1.9) and feeds billing's payer pick.
 *  A9.18: enrolment can name the insurer's plan; blank link fields
 *  inherit the plan's copay/cap/category whitelist. */
export default function Sponsors({ patient, links, sponsors, categoryOptions = [], planOptions = [] }) {
        const { can } = usePermissions();
    const [editing, setEditing] = useState(null);
    const [deleting, setDeleting] = useState(null);

    const form = useForm({ ...emptyLink });
    const canEdit = can('B1.8.edit');

    const startEdit = (l) => {
        setEditing(l);
        form.setData({
            sponsor_id: l.sponsor_id ?? '',
            insurance_plan_id: l.insurance_plan_id ?? '',
            member_no: l.member_no ?? '',
            policy_no: l.policy_no ?? '',
            valid_from: l.valid_from ?? '',
            valid_to: l.valid_to ?? '',
            coverage_limit: l.coverage_limit ?? '',
            copay_pct: l.copay_pct ?? '',
            covers_categories: l.covers_categories ?? [],
            is_primary: l.is_primary,
            notes: l.notes ?? '',
        });
    };

    const cancelEdit = () => { setEditing(null); form.reset(); };

    const submit = (e) => {
        e.preventDefault();
        if (editing) {
            form.put(url(`patients/${patient.id}/sponsors/${editing.id}`), {
                preserveScroll: true, onSuccess: cancelEdit,
            });
        } else {
            form.post(url(`patients/${patient.id}/sponsors`), {
                preserveScroll: true, onSuccess: () => form.reset(),
            });
        }
    };

    const setPrimary = (l) =>
        router.patch(url(`patients/${patient.id}/sponsors/${l.id}/primary`), {}, { preserveScroll: true });

    const destroy = () =>
        router.delete(url(`patients/${patient.id}/sponsors/${deleting.id}`), {
            preserveScroll: true, onFinish: () => setDeleting(null),
        });

    const columns = [
        {
            accessorKey: 'sponsor_name',
            header: 'Sponsor',
            cell: ({ row }) => (
                <div>
                    <div className="flex items-center gap-1.5 font-medium">
                        {row.original.sponsor_name}
                        {row.original.is_primary && <Badge variant="default">Primary</Badge>}
                    </div>
                    <div className="text-xs capitalize text-muted-foreground">
                        {row.original.sponsor_type}
                        {row.original.plan_name && <span> · {row.original.plan_name}</span>}
                    </div>
                </div>
            ),
        },
        {
            accessorKey: 'member_no',
            header: 'Member / policy',
            cell: ({ row }) => (
                <div className="text-sm">
                    {row.original.member_no ?? <span className="text-muted-foreground">—</span>}
                    {row.original.policy_no && (
                        <div className="text-xs text-muted-foreground">Policy {row.original.policy_no}</div>
                    )}
                </div>
            ),
        },
        {
            accessorKey: 'valid_from',
            header: 'Validity',
            cell: ({ row }) => (
                <div className="text-sm">
                    {row.original.valid_from ? formatDate(row.original.valid_from) : '—'}
                    {' → '}
                    {row.original.valid_to ? formatDate(row.original.valid_to) : 'open'}
                </div>
            ),
        },
        {
            accessorKey: 'is_current',
            header: 'Status',
            cell: ({ row }) => (
                <Badge variant={row.original.is_current ? 'success' : 'secondary'}>
                    {row.original.is_current ? 'in force' : 'not in force'}
                </Badge>
            ),
        },
        {
            accessorKey: 'coverage_limit',
            header: 'Limit',
            cell: ({ getValue }) => getValue() != null
                ? <span className="text-sm">{formatCurrency(getValue())}</span>
                : <span className="text-muted-foreground">—</span>,
        },
        {
            accessorKey: 'copay_effective',
            header: 'Co-pay',
            cell: ({ row }) => row.original.copay_effective != null
                ? <span className="text-sm">{row.original.copay_effective}%
                    {row.original.copay_pct == null && <span className="text-xs text-muted-foreground"> (plan)</span>}
                </span>
                : <span className="text-muted-foreground">—</span>,
        },
        {
            accessorKey: 'created_at',
            header: 'Linked',
            cell: ({ row }) => (
                <div>
                    <div className="text-sm">{formatDateTime(row.original.created_at)}</div>
                    <div className="text-xs text-muted-foreground">{row.original.created_by ?? '—'}</div>
                </div>
            ),
        },
        {
            id: 'actions',
            header: 'Actions',
            enableSorting: false,
            cell: ({ row }) => (
                <div className="flex items-center gap-1">
                    {canEdit && !row.original.is_primary && (
                        <ActionButton label="Make primary payer" onClick={() => setPrimary(row.original)}>
                            <Star className="h-4 w-4" />
                        </ActionButton>
                    )}
                    {canEdit && (
                        <ActionButton label="Edit" onClick={() => startEdit(row.original)}>
                            <Pencil className="h-4 w-4" />
                        </ActionButton>
                    )}
                    {can('B1.8.void') && (
                        <ActionButton label="Remove" destructive onClick={() => setDeleting(row.original)}>
                            <Trash2 className="h-4 w-4" />
                        </ActionButton>
                    )}
                </div>
            ),
        },
    ];

    return (
        <AppLayout
            title={`Sponsors — ${patient.name}`}
            description={`${patient.mrn} · Insurance and sponsor coverage. A link in force satisfies sponsor-gated categories and tells billing who pays.`}
            breadcrumbs={[
                { label: 'Patients', href: url('patients') },
                { label: patient.mrn, href: url(`patients/${patient.id}`) },
                { label: 'Sponsors' },
            ]}
        >



            <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
                {(editing ? canEdit : can('B1.8.create')) && (
                    <Section title={editing ? 'Edit coverage' : 'Link a sponsor'} icon={ShieldCheck}>
                        <form onSubmit={submit} className="space-y-4">
                            <FormField label="Sponsor" required error={form.errors.sponsor_id}>
                                <SearchableSelect value={form.data.sponsor_id}
                                    onChange={(v) => form.setData((d) => ({ ...d, sponsor_id: v, insurance_plan_id: '' }))}
                                    options={sponsors.map((s) => ({ value: s.id, label: `${s.name} (${s.sponsor_type})` }))}
                                />
                            </FormField>
                            {/* A9.18 — plan picker: only the chosen insurer's plans. */}
                            <FormField label="Plan" error={form.errors.insurance_plan_id}>
                                <SearchableSelect value={form.data.insurance_plan_id}
                                    onChange={(v) => form.setData('insurance_plan_id', v)}
                                    options={planOptions
                                        .filter((p) => !form.data.sponsor_id || p.sponsor_id === Number(form.data.sponsor_id))
                                        .map((p) => ({ value: p.id, label: p.name }))}
                                    placeholder={form.data.sponsor_id ? '— plan (optional) —' : 'Pick a sponsor first'}
                                    disabled={!form.data.sponsor_id} />
                            </FormField>
                            <div className="grid grid-cols-2 gap-4">
                                <FormField label="Member no." error={form.errors.member_no}>
                                    <Input value={form.data.member_no}
                                        onChange={(e) => form.setData('member_no', e.target.value)} />
                                </FormField>
                                <FormField label="Policy no." error={form.errors.policy_no}>
                                    <Input value={form.data.policy_no}
                                        onChange={(e) => form.setData('policy_no', e.target.value)} />
                                </FormField>
                            </div>
                            <div className="grid grid-cols-2 gap-4">
                                <FormField label="Valid from" error={form.errors.valid_from}>
                                    <DatePicker clearable value={form.data.valid_from}
                                        onChange={(d) => form.setData('valid_from', d)} />
                                </FormField>
                                <FormField label="Valid to" error={form.errors.valid_to}
                                    hint="Leave empty for open-ended">
                                    <DatePicker clearable value={form.data.valid_to}
                                        onChange={(d) => form.setData('valid_to', d)} />
                                </FormField>
                            </div>
                            <FormField label="Coverage limit" error={form.errors.coverage_limit}
                                hint="Leave empty for unlimited">
                                <Input type="number" min="0" step="0.01" value={form.data.coverage_limit}
                                    onChange={(e) => form.setData('coverage_limit', e.target.value)} />
                            </FormField>
                            {/* A9.20 — member co-pay overrides the sponsor's plan default. */}
                            <FormField label="Co-pay %" error={form.errors.copay_pct}
                                hint="Share the patient pays — empty inherits the sponsor's plan default.">
                                <Input type="number" min="0" max="100" step="0.01" value={form.data.copay_pct}
                                    onChange={(e) => form.setData('copay_pct', e.target.value)} />
                            </FormField>
                            {categoryOptions.length > 0 && (
                                <FormField label="Covers service categories" error={form.errors.covers_categories}
                                    hint="None ticked = covers everything.">
                                    <div className="flex flex-wrap gap-2">
                                        {categoryOptions.map((c) => (
                                            <label key={c.id} className="flex items-center gap-2 rounded-md border px-3 py-1.5 text-sm">
                                                <Checkbox
                                                    checked={form.data.covers_categories.includes(c.id)}
                                                    onChange={(e) => form.setData('covers_categories',
                                                        e.target.checked
                                                            ? [...form.data.covers_categories, c.id]
                                                            : form.data.covers_categories.filter((v) => v !== c.id))}
                                                />
                                                {c.name}
                                            </label>
                                        ))}
                                    </div>
                                </FormField>
                            )}
                            <FormField label="Notes" error={form.errors.notes}>
                                <Input value={form.data.notes}
                                    onChange={(e) => form.setData('notes', e.target.value)} />
                            </FormField>
                            <label className="flex cursor-pointer items-center gap-2 text-sm">
                                <Checkbox checked={form.data.is_primary}
                                    onChange={(e) => form.setData('is_primary', e.target.checked)} />
                                Primary payer (bills here first)
                            </label>
                            <div className="flex gap-2">
                                <Button type="submit" size="sm" disabled={form.processing}>
                                    {form.processing ? 'Saving…' : editing ? 'Save changes' : 'Link sponsor'}
                                </Button>
                                {editing && (
                                    <Button type="button" variant="outline" size="sm" onClick={cancelEdit}>
                                        Cancel
                                    </Button>
                                )}
                            </div>
                        </form>
                    </Section>
                )}

                <Section title="Coverage" icon={Building2}
                    className={(editing ? canEdit : can('B1.8.create')) ? 'lg:col-span-2' : 'lg:col-span-3'}>
                    <DataTable columns={columns} data={links}
                        searchPlaceholder="Search coverage…"
                        emptyTitle="No sponsors linked"
                        emptyDescription="Link an insurer, employer or scheme that pays for this patient." />
                </Section>
            </div>

            <Dialog open={Boolean(deleting)} onOpenChange={(open) => !open && setDeleting(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Remove link to “{deleting?.sponsor_name}”?</DialogTitle>
                        <DialogDescription>
                            The coverage row is soft-deleted and retained for audit. If it was
                            satisfying a sponsor-gated category, future changes to that category
                            will be blocked until another link is in force.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDeleting(null)}>Cancel</Button>
                        <Button variant="destructive" onClick={destroy}>Remove link</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
