import { useState } from 'react';
import { useForm } from '@inertiajs/react';
import { Pencil } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { DataTable } from '@/src/components/data-display/data-table';
import { Badge } from '@/src/components/ui/badges';
import { ActionButton, Button } from '@/src/components/ui/buttons';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/src/components/ui/dialogs';
import { FormField } from '@/src/components/ui/forms';
import { Checkbox, Input } from '@/src/components/ui/inputs';
import { usePermissions } from '@/src/hooks/use-permissions';
import { url } from '@/src/lib/url';

/** A9.6 — Payment-method settings. The method list is fixed code
 *  vocabulary (Payment::METHODS); this page only renames labels and
 *  flips enabled / requires-reference per company. */
export default function PaymentMethods({ rows, enabledCount }) {
    const { can } = usePermissions();
    const canEdit = can('A9.6.edit');
    const [editing, setEditing] = useState(null);

    const form = useForm({ label: '', enabled: true, requires_reference: false });

    const openEdit = (row) => {
        form.setData({
            label: row.label,
            enabled: row.enabled,
            requires_reference: row.requires_reference,
        });
        form.clearErrors();
        setEditing(row);
    };

    const submit = () =>
        form.put(url(`settings/payment-methods/${editing.method}`), {
            preserveScroll: true,
            onSuccess: () => setEditing(null),
        });

    const columns = [
        { accessorKey: 'method', header: 'Method key', cell: ({ getValue }) => <Badge variant="outline" className="font-mono">{getValue()}</Badge> },
        { accessorKey: 'label', header: 'Display label' },
        {
            accessorKey: 'enabled', header: 'Enabled',
            cell: ({ getValue }) => (getValue() ? <Badge variant="success">enabled</Badge> : <Badge variant="secondary">off</Badge>),
        },
        {
            accessorKey: 'requires_reference', header: 'Reference required',
            cell: ({ getValue }) => (getValue() ? <Badge variant="info">yes</Badge> : <span className="text-muted-foreground">—</span>),
        },
        { accessorKey: 'payments', header: 'Payments' },
        { accessorKey: 'refunds', header: 'Refunds' },
        ...(canEdit ? [{
            id: 'actions',
            header: '',
            cell: ({ row }) => (
                <ActionButton size="sm" variant="ghost" onClick={() => openEdit(row.original)}>
                    <Pencil className="h-4 w-4" />
                </ActionButton>
            ),
        }] : []),
    ];

    return (
        <AppLayout
            title="Payment Methods"
            description="Till methods are a fixed vocabulary — relabel them, switch them off, or require a transaction reference."
        >
            <DataTable columns={columns} data={rows}
                searchPlaceholder="Search methods…"
                emptyTitle="No methods" />

            <Dialog open={Boolean(editing)} onOpenChange={(o) => !o && setEditing(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Configure {editing?.method}</DialogTitle>
                        <DialogDescription>
                            Disabling stops NEW collections/refunds on this method — history keeps its recorded method.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-3">
                        <FormField label="Display label" required error={form.errors.label}>
                            <Input value={form.data.label} maxLength={40}
                                onChange={(e) => form.setData('label', e.target.value)} />
                        </FormField>
                        <FormField error={form.errors.enabled}>
                            <label className="flex items-center gap-2 text-sm">
                                <Checkbox checked={form.data.enabled}
                                    onChange={(e) => form.setData('enabled', e.target.checked)} />
                                {enabledCount === 1 && editing?.enabled
                                    ? 'Enabled — the last method cannot be switched off'
                                    : 'Offered on the till'}
                            </label>
                        </FormField>
                        <FormField error={form.errors.requires_reference}>
                            <label className="flex items-center gap-2 text-sm">
                                <Checkbox checked={form.data.requires_reference}
                                    onChange={(e) => form.setData('requires_reference', e.target.checked)} />
                                Requires a transaction reference (mobile code, card auth, slip no.)
                            </label>
                        </FormField>
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setEditing(null)}>Cancel</Button>
                        <Button onClick={submit} disabled={form.processing}>Save</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
