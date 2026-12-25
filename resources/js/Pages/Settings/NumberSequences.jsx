import { useState } from 'react';
import { useForm } from '@inertiajs/react';
import { Download, Pencil } from 'lucide-react';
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
import { Input } from '@/src/components/ui/inputs';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

/** A1.9 — Number sequence settings. Rows come from first use (D-10);
 *  this page only reconfigures prefix / pad / next number (forward only). */
export default function NumberSequences({ rows }) {
    const { can } = usePermissions();
    const canEdit = can('A1.9.edit');
    const [editing, setEditing] = useState(null);

    const form = useForm({ prefix: '', next_number: 0, pad_length: 6 });

    const openEdit = (row) => {
        form.setData({ prefix: row.prefix, next_number: row.next_number, pad_length: row.pad_length });
        form.clearErrors();
        setEditing(row);
    };

    const submit = () =>
        form.put(url(`settings/number-sequences/${editing.id}`), {
            preserveScroll: true,
            onSuccess: () => setEditing(null),
        });

    const columns = [
        {
            accessorKey: 'document_type',
            header: 'Document type',
            cell: ({ getValue }) => <Badge variant="outline" className="font-mono">{getValue()}</Badge>,
        },
        { accessorKey: 'prefix', header: 'Prefix', cell: ({ getValue }) => <span className="font-mono">{getValue()}</span> },
        { accessorKey: 'next_number', header: 'Next number' },
        { accessorKey: 'pad_length', header: 'Pad' },
        {
            accessorKey: 'next_issued',
            header: 'Next issued',
            cell: ({ getValue }) => <span className="font-mono font-medium">{getValue()}</span>,
        },
        {
            accessorKey: 'updated_at',
            header: 'Updated',
            cell: ({ getValue }) => (getValue() ? formatDateTime(getValue()) : '—'),
        },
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
            title="Number Sequences"
            description="Document number prefixes and counters (D-10, F-9). Rows appear on first use — the next number may only move forward."
        >
            <div className="mb-3 flex justify-end">
                <Button variant="outline" size="sm" href={url('settings/number-sequences-export')}>
                    <Download className="mr-1.5 h-4 w-4" /> Export CSV
                </Button>
            </div>

            <DataTable
                columns={columns}
                data={rows}
                searchPlaceholder="Search document type…"
                emptyTitle="No sequences yet"
            />

            <Dialog open={Boolean(editing)} onOpenChange={(o) => !o && setEditing(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Configure {editing?.document_type}</DialogTitle>
                        <DialogDescription>
                            Changes affect only numbers issued after saving — existing documents keep their numbers.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid grid-cols-2 gap-3">
                        <FormField label="Prefix" required error={form.errors.prefix}>
                            <Input value={form.data.prefix}
                                onChange={(e) => form.setData('prefix', e.target.value)} />
                        </FormField>
                        <FormField label="Pad length" required error={form.errors.pad_length}
                            hint="Digits in the number part (2–12).">
                            <Input type="number" min="2" max="12" value={form.data.pad_length}
                                onChange={(e) => form.setData('pad_length', e.target.valueAsNumber)} />
                        </FormField>
                        <FormField label="Next number" required error={form.errors.next_number}
                            hint={`Forward only — currently ${editing?.next_number}.`}
                            className="col-span-2">
                            <Input type="number" min={editing?.next_number} value={form.data.next_number}
                                onChange={(e) => form.setData('next_number', e.target.valueAsNumber)} />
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
