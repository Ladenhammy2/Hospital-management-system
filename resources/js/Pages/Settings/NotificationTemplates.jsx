import { useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import { Download, Mail, MessageSquare, Pencil, RotateCcw } from 'lucide-react';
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

const channelIcon = { sms: MessageSquare, email: Mail };

/** A1.8 — Notification templates: message text per fixed key, with
 *  {{merge_field}} substitution. Keys without an active row fall back
 *  to the producer's built-in wording. */
export default function NotificationTemplates({ rows }) {
    const { can } = usePermissions();
    const canEdit = can('A1.8.edit');
    const canVoid = can('A1.8.void');

    const [editing, setEditing] = useState(null);
    const [resetting, setResetting] = useState(null);

    const form = useForm({ subject: '', body: '', is_active: true });

    const openEdit = (row) => {
        form.setData({ subject: row.subject ?? '', body: row.body ?? '', is_active: row.is_active });
        form.clearErrors();
        setEditing(row);
    };

    const submit = () => form.put(url(`settings/notification-templates/${editing.template_key}`), {
        preserveScroll: true,
        onSuccess: () => setEditing(null),
    });

    const reset = () => router.delete(url(`settings/notification-templates/${resetting.template_key}`), {
        preserveScroll: true,
        onFinish: () => setResetting(null),
    });

    const columns = [
        {
            accessorKey: 'label', header: 'Template',
            cell: ({ row }) => {
                const Icon = channelIcon[row.original.channel] ?? MessageSquare;
                return (
                    <div className="flex items-center gap-2">
                        <Icon className="h-4 w-4 text-muted-foreground" />
                        <div>
                            <div className="font-medium">{row.original.label}</div>
                            <div className="font-mono text-xs text-muted-foreground">{row.original.template_key}</div>
                        </div>
                    </div>
                );
            },
        },
        {
            accessorKey: 'channel', header: 'Channel',
            cell: ({ getValue }) => <Badge variant="secondary" className="uppercase">{getValue()}</Badge>,
        },
        {
            accessorKey: 'configured', header: 'State',
            cell: ({ row }) => row.original.configured
                ? (row.original.is_active ? <Badge variant="success">Active</Badge> : <Badge variant="warning">Inactive</Badge>)
                : <Badge variant="secondary">Built-in default</Badge>,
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
            title="Notification Templates"
            description="Message text per notification. Keys without an active row keep the built-in wording."
            breadcrumbs={[{ label: 'Administration' }, { label: 'Notification templates' }]}
            actions={can('A1.8.export') && (
                <Button variant="outline" asChild>
                    <a href={url('settings/notification-templates-export')}>
                        <Download className="h-4 w-4" /> Export CSV
                    </a>
                </Button>
            )}
        >
            <DataTable columns={columns} data={rows} searchPlaceholder="Search templates…" emptyTitle="No templates" />

            <Dialog open={Boolean(editing)} onOpenChange={(o) => !o && setEditing(null)}>
                <DialogContent className="max-w-2xl">
                    <DialogHeader>
                        <DialogTitle>{editing?.label}</DialogTitle>
                        <DialogDescription>
                            Sent via {editing?.channel}. Unrecognised merge fields are stripped — never sent raw.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-3">
                        {editing?.has_subject && (
                            <FormField label="Subject" required error={form.errors.subject}>
                                <Input value={form.data.subject} onChange={(e) => form.setData('subject', e.target.value)} />
                            </FormField>
                        )}
                        <FormField label="Body" required error={form.errors.body}>
                            <Textarea rows={5} value={form.data.body} onChange={(e) => form.setData('body', e.target.value)} />
                        </FormField>
                        <FormField label="Active" error={form.errors.is_active}
                            hint="Inactive rows are ignored — the built-in wording applies.">
                            <label className="flex h-9 items-center gap-2 text-sm">
                                <Checkbox checked={form.data.is_active} onChange={(e) => form.setData('is_active', e.target.checked)} />
                                Template active
                            </label>
                        </FormField>
                        <div className="rounded-md border bg-muted/40 p-3">
                            <div className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Merge fields</div>
                            <div className="mt-1.5 flex flex-wrap gap-1.5">
                                {(editing?.fields ?? []).map((f) => (
                                    <code key={f} className="rounded bg-background px-1.5 py-0.5 font-mono text-xs">{`{{${f}}}`}</code>
                                ))}
                            </div>
                        </div>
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
                            Removes the configured text — the built-in wording applies again.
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
