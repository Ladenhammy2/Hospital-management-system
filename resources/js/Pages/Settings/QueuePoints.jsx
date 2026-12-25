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

/** A10.2 — queue/token point settings. The configurable lanes are
 *  the ones VisitService::SERVICE_FLOW implements; this page only
 *  relabels them, flips enabled, and re-letters the token prefix
 *  per company. */
export default function QueuePoints({ rows, enabledCount }) {
    const { can } = usePermissions();
    const canEdit = can('A10.2.edit');
    const [editing, setEditing] = useState(null);

    const form = useForm({ label: '', enabled: true, prefix: '' });

    const openEdit = (row) => {
        form.setData({ label: row.label, enabled: row.enabled, prefix: row.prefix });
        form.clearErrors();
        setEditing(row);
    };

    const submit = () =>
        form.put(url(`settings/queue-points/${editing.point}`), {
            preserveScroll: true,
            onSuccess: () => setEditing(null),
        });

    const columns = [
        { accessorKey: 'point', header: 'Lane key', cell: ({ getValue }) => <Badge variant="outline" className="font-mono">{getValue()}</Badge> },
        { accessorKey: 'label', header: 'Display label' },
        { accessorKey: 'prefix', header: 'Token prefix', cell: ({ getValue }) => <Badge variant="secondary" className="font-mono">{getValue()}-##</Badge> },
        {
            accessorKey: 'enabled', header: 'Enabled',
            cell: ({ row }) => (row.original.enabled
                ? <Badge variant="success">enabled</Badge>
                : <Badge variant="secondary">off</Badge>),
        },
        {
            accessorKey: 'live_today', header: 'Live today',
            cell: ({ getValue }) => (getValue() > 0 ? <Badge variant="warning">{getValue()}</Badge> : <span className="text-muted-foreground">0</span>),
        },
        { accessorKey: 'total_today', header: 'Tokens today' },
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
            title="Queue / Token Points"
            description="Queue lanes are a fixed flow — relabel them, re-letter their token prefix, or take a lane out of service."
        >
            <DataTable columns={columns} data={rows}
                searchPlaceholder="Search lanes…"
                emptyTitle="No lanes" />

            <Dialog open={Boolean(editing)} onOpenChange={(o) => !o && setEditing(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Configure {editing?.point}</DialogTitle>
                        <DialogDescription>
                            Disabling hides the lane from the desk and board and refuses new tokens — today's open tokens keep flowing.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-3">
                        <FormField label="Display label" required error={form.errors.label}>
                            <Input value={form.data.label} maxLength={40}
                                onChange={(e) => form.setData('label', e.target.value)} />
                        </FormField>
                        <FormField label="Token prefix" required error={form.errors.prefix}
                            description="The letter printed on slips and called on the board (e.g. T-03).">
                            <Input value={form.data.prefix} maxLength={1}
                                onChange={(e) => form.setData('prefix', e.target.value.toUpperCase())} />
                        </FormField>
                        <FormField error={form.errors.enabled}>
                            <label className="flex items-center gap-2 text-sm">
                                <Checkbox checked={form.data.enabled}
                                    onChange={(e) => form.setData('enabled', e.target.checked)} />
                                {editing?.structural
                                    ? 'Enabled — reception is the entry lane and cannot be switched off'
                                    : editing?.live_today > 0 && editing?.enabled
                                        ? `Enabled — ${editing.live_today} token(s) are still live at this lane`
                                        : 'Lane open for token calls'}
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
