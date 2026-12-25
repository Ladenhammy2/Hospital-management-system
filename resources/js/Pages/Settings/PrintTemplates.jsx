import { useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import { Download, Pencil, RotateCcw } from 'lucide-react';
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
import { Checkbox, Input, Textarea } from '@/src/components/ui/inputs';
import { usePermissions } from '@/src/hooks/use-permissions';
import { url } from '@/src/lib/url';

/** A1.10 — Print templates: letterhead furniture per document type.
 *  Types are fixed by code; a type with no configured row keeps the
 *  page's built-in layout. */
export default function PrintTemplates({ rows }) {
    const { can } = usePermissions();
    const canEdit = can('A1.10.edit');
    const canVoid = can('A1.10.void');

    const [editing, setEditing] = useState(null);
    const [resetting, setResetting] = useState(null);

    const form = useForm({ show_logo: true, header_line: '', footer_line: '', terms_text: '' });

    const openEdit = (row) => {
        form.setData({
            show_logo: row.show_logo,
            header_line: row.header_line ?? '',
            footer_line: row.footer_line ?? '',
            terms_text: row.terms_text ?? '',
        });
        form.clearErrors();
        setEditing(row);
    };

    const submit = () => form.put(url(`settings/print-templates/${editing.document_type}`), {
        preserveScroll: true,
        onSuccess: () => setEditing(null),
    });

    const reset = () => router.delete(url(`settings/print-templates/${resetting.document_type}`), {
        preserveScroll: true,
        onFinish: () => setResetting(null),
    });

    const columns = [
        { accessorKey: 'label', header: 'Document type' },
        {
            accessorKey: 'configured', header: 'State',
            cell: ({ getValue }) => getValue()
                ? <Badge variant="success">Configured</Badge>
                : <Badge variant="secondary">Built-in default</Badge>,
        },
        {
            accessorKey: 'header_line', header: 'Header',
            cell: ({ getValue }) => getValue() ?? '—',
        },
        {
            accessorKey: 'footer_line', header: 'Footer',
            cell: ({ getValue }) => getValue() ?? '—',
        },
        ...(canEdit || canVoid ? [{
            id: 'actions', header: '',
            cell: ({ row }) => (
                <div className="flex items-center justify-end gap-1">
                    {canEdit && (
                        <ActionButton label="Configure" onClick={() => openEdit(row.original)}>
                            <Pencil />
                        </ActionButton>
                    )}
                    {canVoid && row.original.configured && (
                        <ActionButton label="Reset to default" destructive onClick={() => setResetting(row.original)}>
                            <RotateCcw />
                        </ActionButton>
                    )}
                </div>
            ),
        }] : []),
    ];

    return (
        <AppLayout
            title="Print Templates"
            description="Letterhead furniture per printed document. Types without a configured row keep their built-in layout."
            breadcrumbs={[{ label: 'Administration' }, { label: 'Print templates' }]}
            actions={can('A1.10.export') && (
                <Button variant="outline" asChild>
                    <a href={url('settings/print-templates-export')}>
                        <Download className="h-4 w-4" /> Export CSV
                    </a>
                </Button>
            )}
        >
            <DataTable columns={columns} data={rows} searchPlaceholder="Search document types…" emptyTitle="No document types" />

            <Dialog open={Boolean(editing)} onOpenChange={(o) => !o && setEditing(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{editing?.label}</DialogTitle>
                        <DialogDescription>
                            Applies to every {editing?.label?.toLowerCase()} printed from now on. Empty fields render nothing.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-3">
                        <FormField label="Show logo" error={form.errors.show_logo}
                            hint="Company logo from the hospital profile at the head of the document.">
                            <label className="flex h-9 items-center gap-2 text-sm">
                                <Checkbox checked={form.data.show_logo} onChange={(e) => form.setData('show_logo', e.target.checked)} />
                                Show company logo
                            </label>
                        </FormField>
                        <FormField label="Header line" error={form.errors.header_line}
                            hint="One line under the company name — e.g. a tagline or licence number.">
                            <Input value={form.data.header_line} onChange={(e) => form.setData('header_line', e.target.value)} />
                        </FormField>
                        <FormField label="Footer line" error={form.errors.footer_line}
                            hint="One line at the bottom — e.g. contacts or a thank-you note.">
                            <Input value={form.data.footer_line} onChange={(e) => form.setData('footer_line', e.target.value)} />
                        </FormField>
                        <FormField label="Terms" error={form.errors.terms_text}
                            hint="Small print — payment terms, return policy, disclaimer.">
                            <Textarea rows={4} value={form.data.terms_text} onChange={(e) => form.setData('terms_text', e.target.value)} />
                        </FormField>
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setEditing(null)}>Cancel</Button>
                        <Button onClick={submit} disabled={form.processing}>Save</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={Boolean(resetting)} onOpenChange={(o) => !o && setResetting(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Reset {resetting?.label}?</DialogTitle>
                        <DialogDescription>
                            Removes the configured furniture — the built-in layout applies again.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setResetting(null)}>Cancel</Button>
                        <Button variant="destructive" onClick={reset}>Reset</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
