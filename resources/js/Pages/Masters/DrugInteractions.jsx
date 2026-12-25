import { useState } from 'react';
import { useForm } from '@inertiajs/react';
import { Pencil, Plus, Trash2 } from 'lucide-react';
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
import { Input } from '@/src/components/ui/inputs';
import { usePermissions } from '@/src/hooks/use-permissions';
import { url } from '@/src/lib/url';

const EMPTY = { generic_a_id: '', generic_b_id: '', severity: 'moderate', description: '' };

/** A8.15 — generic × generic interaction pairs. Rows key on generic
 *  names so every brand inherits the rule; moderate/major flag the
 *  prescription line and demand a reasoned override at signing (C-2),
 *  minor leaves a soft note only. */
export default function DrugInteractions({ rows, genericOptions, severities }) {
    const { can } = usePermissions();
    const canCreate = can('A8.15.create');
    const canEdit = can('A8.15.edit');
    const canVoid = can('A8.15.void');
    const [dialog, setDialog] = useState(false);
    const [editing, setEditing] = useState(null);

    const form = useForm({ ...EMPTY });

    const openAdd = () => { setEditing(null); form.setData({ ...EMPTY }); form.clearErrors(); setDialog(true); };
    const openEdit = (r) => {
        setEditing(r);
        form.setData({ generic_a_id: '', generic_b_id: '', severity: r.severity, description: r.description ?? '' });
        form.clearErrors();
        setDialog(true);
    };

    const submit = () => {
        if (editing) {
            form.transform((d) => ({ severity: d.severity, description: d.description }))
                .put(url(`masters/drug-interactions/${editing.id}`), { preserveScroll: true, onSuccess: () => setDialog(false) });
        } else {
            form.transform((d) => ({ ...d }))
                .post(url('masters/drug-interactions'), { preserveScroll: true, onSuccess: () => setDialog(false) });
        }
    };
    const destroy = (r) => form.transform(() => ({}))
        .delete(url(`masters/drug-interactions/${r.id}`), { preserveScroll: true });

    const columns = [
        { id: 'pair', header: 'Pair', cell: ({ row }) => <span className="font-medium">{row.original.generic_a} × {row.original.generic_b}</span> },
        {
            accessorKey: 'severity', header: 'Severity',
            cell: ({ getValue }) => (
                <Badge variant={getValue() === 'major' ? 'destructive' : getValue() === 'moderate' ? 'warning' : 'outline'}>
                    {getValue()}
                </Badge>
            ),
        },
        { accessorKey: 'description', header: 'Effect', cell: ({ getValue }) => <span className="text-xs text-muted-foreground">{getValue() ?? '—'}</span> },
        ...((canEdit || canVoid) ? [{
            id: 'actions', header: '',
            cell: ({ row }) => (
                <div className="flex justify-end gap-1">
                    {canEdit && <ActionButton size="sm" variant="ghost" onClick={() => openEdit(row.original)}><Pencil className="h-4 w-4" /></ActionButton>}
                    {canVoid && <ActionButton size="sm" variant="ghost" onClick={() => destroy(row.original)}><Trash2 className="h-4 w-4 text-red-600" /></ActionButton>}
                </div>
            ),
        }] : []),
    ];

    return (
        <AppLayout
            title="Drug Interactions"
            description="A8.15 — generic-name pairs that flag the prescription line at add and gate signing (C-2). Pair order doesn't matter."
            breadcrumbs={[{ label: 'Masters' }, { label: 'Drug interactions' }]}
        >
            <Section title="Interaction pairs" description="Both drugs must link a generic name on the A8.3 form for the scan to see them."
                actions={canCreate && <Button size="sm" onClick={openAdd}><Plus className="h-4 w-4" /> Add pair</Button>}>
                <DataTable columns={columns} data={rows} pageSize={15}
                    searchPlaceholder="Search pairs…"
                    empty={{ title: 'No interactions', description: 'Register generic pairs here — the Rx signer checks them automatically.' }} />
            </Section>

            <Dialog open={dialog} onOpenChange={setDialog}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{editing ? 'Edit' : 'Add'} interaction</DialogTitle>
                        <DialogDescription>
                            {editing ? `${editing.generic_a} × ${editing.generic_b}` : 'Pick the two generic names — order doesn’t matter.'}
                        </DialogDescription>
                    </DialogHeader>
                    {!editing && (
                        <div className="grid grid-cols-2 gap-3">
                            <FormField label="Generic A" required error={form.errors.generic_a_id}>
                                <SearchableSelect value={form.data.generic_a_id}
                                    onChange={(v) => form.setData('generic_a_id', v)}
                                    options={genericOptions} placeholder="— generic —" />
                            </FormField>
                            <FormField label="Generic B" required error={form.errors.generic_b_id}>
                                <SearchableSelect value={form.data.generic_b_id}
                                    onChange={(v) => form.setData('generic_b_id', v)}
                                    options={genericOptions} placeholder="— generic —" />
                            </FormField>
                        </div>
                    )}
                    <FormField label="Severity" required error={form.errors.severity}
                        hint="major/moderate need an override at signing; minor is advisory only">
                        <SearchableSelect value={form.data.severity}
                            onChange={(v) => form.setData('severity', v)}
                            options={severities.map((s) => ({ value: s, label: s }))} />
                    </FormField>
                    <FormField label="Effect / note" error={form.errors.description}>
                        <Input value={form.data.description} maxLength={300}
                            onChange={(e) => form.setData('description', e.target.value)}
                            placeholder="e.g. increased bleeding risk" />
                    </FormField>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setDialog(false)}>Cancel</Button>
                        <Button onClick={submit}
                            disabled={editing ? false : (!form.data.generic_a_id || !form.data.generic_b_id)}>
                            {editing ? 'Save' : 'Add'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
