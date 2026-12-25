import { useState } from 'react';
import { useForm } from '@inertiajs/react';
import { Pencil, Plus, Power, Trash2 } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { Badge } from '@/src/components/ui/badges';
import { ActionButton, Button } from '@/src/components/ui/buttons';
import {
    Dialog, DialogContent, DialogDescription, DialogFooter,
    DialogHeader, DialogTitle,
} from '@/src/components/ui/dialogs';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { FormField } from '@/src/components/ui/forms';
import { Checkbox, Input } from '@/src/components/ui/inputs';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { usePermissions } from '@/src/hooks/use-permissions';
import { url } from '@/src/lib/url';

const emptyRow = {
    doctor_profile_id: '', clinic_id: '', visit_type: '', patient_category_id: '',
    fee: '', display_order: 0, active: true,
};

/** A9.5 — consultation fee schedules. Each row prices a doctor for a
 *  (clinic, visit type, patient category) context — a blank dim is a
 *  wildcard; the most specific row wins at booking; no match falls
 *  back to the doctor's flat consultation fee. */
export default function FeeSchedules({ rows, doctorOptions, clinicOptions, categoryOptions, visitTypes }) {
    const { can } = usePermissions();
    const canCreate = can('A9.5.create');
    const canEdit = can('A9.5.edit');
    const canVoid = can('A9.5.void');
    const [dialog, setDialog] = useState(false);
    const [editing, setEditing] = useState(null);

    const form = useForm({ ...emptyRow });

    const openAdd = () => { setEditing(null); form.setData({ ...emptyRow }); form.clearErrors(); setDialog(true); };
    const openEdit = (r) => {
        setEditing(r);
        form.setData({
            doctor_profile_id: r.doctor_profile_id ?? '',
            clinic_id: r.clinic_id ?? '',
            visit_type: r.visit_type === 'any' ? '' : r.visit_type,
            patient_category_id: r.patient_category_id ?? '',
            fee: String(r.fee),
            display_order: 0,
            active: r.active,
        });
        form.clearErrors();
        setDialog(true);
    };

    const submit = () => {
        const data = {
            ...form.data,
            clinic_id: form.data.clinic_id || null,
            visit_type: form.data.visit_type || null,
            patient_category_id: form.data.patient_category_id || null,
            fee: parseFloat(form.data.fee),
        };
        if (editing) {
            form.transform(() => data).put(url(`billing/fee-schedules/${editing.id}`), {
                preserveScroll: true, onSuccess: () => setDialog(false),
            });
        } else {
            form.transform(() => data).post(url('billing/fee-schedules'), {
                preserveScroll: true, onSuccess: () => setDialog(false),
            });
        }
    };

    const toggle = (r) => form.transform(() => ({}))
        .patch(url(`billing/fee-schedules/${r.id}/status`), { preserveScroll: true });
    const destroy = (r) => form.transform(() => ({}))
        .delete(url(`billing/fee-schedules/${r.id}`), { preserveScroll: true });

    const columns = [
        { accessorKey: 'doctor', header: 'Doctor' },
        { accessorKey: 'clinic', header: 'Clinic' },
        { accessorKey: 'visit_type', header: 'Visit type', cell: ({ getValue }) => <span className="capitalize">{getValue()}</span> },
        { accessorKey: 'patient_category', header: 'Category' },
        { accessorKey: 'fee', header: 'Fee', cell: ({ getValue }) => <MoneyDisplay amount={getValue()} /> },
        {
            accessorKey: 'active', header: 'Status',
            cell: ({ row }) => row.original.deleted
                ? <Badge variant="secondary">removed</Badge>
                : <Badge variant={row.original.active ? 'success' : 'secondary'}>{row.original.active ? 'active' : 'off'}</Badge>,
        },
        ...((canEdit || canVoid) ? [{
            id: 'actions', header: '',
            cell: ({ row }) => row.original.deleted ? null : (
                <div className="flex justify-end gap-1">
                    {canEdit && (
                        <>
                            <ActionButton size="sm" variant="ghost" onClick={() => openEdit(row.original)}><Pencil className="h-4 w-4" /></ActionButton>
                            <ActionButton size="sm" variant="ghost" onClick={() => toggle(row.original)}><Power className="h-4 w-4" /></ActionButton>
                        </>
                    )}
                    {canVoid && (
                        <ActionButton size="sm" variant="ghost" onClick={() => destroy(row.original)}><Trash2 className="h-4 w-4 text-red-600" /></ActionButton>
                    )}
                </div>
            ),
        }] : []),
    ];

    return (
        <AppLayout
            title="Consultation Fee Schedules"
            description="A9.5 — per-doctor consult fees by clinic, visit type and patient category. Blank dims are wildcards; the most specific row wins at booking."
            breadcrumbs={[{ label: 'Billing' }, { label: 'Fee schedules' }]}
        >
            <Section title="Schedules" description="Resolved at booking — the fee snapshots onto the appointment."
                actions={canCreate && <Button size="sm" onClick={openAdd}><Plus className="h-4 w-4" /> Add schedule</Button>}>
                <DataTable columns={columns} data={rows} pageSize={15}
                    searchPlaceholder="Search schedules…"
                    empty={{ title: 'No fee schedules', description: 'Every doctor bills their flat consultation fee until a schedule matches.' }} />
            </Section>

            <Dialog open={dialog} onOpenChange={setDialog}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{editing ? 'Edit' : 'Add'} fee schedule</DialogTitle>
                        <DialogDescription>
                            Blank dims are wildcards — e.g. doctor + no dims = the doctor's default scheduled fee.
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Doctor" required error={form.errors.doctor_profile_id}>
                        <SearchableSelect value={form.data.doctor_profile_id}
                            onChange={(v) => form.setData('doctor_profile_id', v)}
                            options={doctorOptions} placeholder="— doctor —" />
                    </FormField>
                    <div className="grid grid-cols-2 gap-3">
                        <FormField label="Clinic" error={form.errors.clinic_id}>
                            <SearchableSelect value={form.data.clinic_id}
                                onChange={(v) => form.setData('clinic_id', v)}
                                options={clinicOptions} placeholder="Any clinic" />
                        </FormField>
                        <FormField label="Visit type" error={form.errors.visit_type}>
                            <SearchableSelect value={form.data.visit_type}
                                onChange={(v) => form.setData('visit_type', v)}
                                options={visitTypes.map((t) => ({ value: t, label: t.replace('_', ' ') }))}
                                placeholder="Any type" />
                        </FormField>
                        <FormField label="Patient category" error={form.errors.patient_category_id}>
                            <SearchableSelect value={form.data.patient_category_id}
                                onChange={(v) => form.setData('patient_category_id', v)}
                                options={categoryOptions} placeholder="Any category" />
                        </FormField>
                        <FormField label="Fee" required error={form.errors.fee}>
                            <Input type="number" step="any" min="0" value={form.data.fee}
                                onChange={(e) => form.setData('fee', e.target.value)} />
                        </FormField>
                    </div>
                    <FormField error={form.errors.active}>
                        <label className="flex items-center gap-2 text-sm">
                            <Checkbox checked={form.data.active}
                                onChange={(e) => form.setData('active', e.target.checked)} />
                            Active
                        </label>
                    </FormField>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setDialog(false)}>Cancel</Button>
                        <Button onClick={submit}
                            disabled={!form.data.doctor_profile_id || !(parseFloat(form.data.fee) >= 0)}>
                            {editing ? 'Save' : 'Add'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
