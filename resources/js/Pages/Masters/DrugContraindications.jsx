import { useState } from 'react';
import { useForm } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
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

const EMPTY = { generic_name_id: '', condition: '', code: '', severity: 'moderate', warning: '' };

/** A8.16 — generic × condition contraindications: a generic must not
 *  be prescribed when the patient carries a matching condition. The
 *  condition field substring-matches the condition name, the code
 *  field prefix-matches the ICD code — at least one is required. */
export default function DrugContraindications({ rows, genericOptions, severities }) {
    const { can } = usePermissions();
    const canCreate = can('A8.16.create');
    const canVoid = can('A8.16.void');
    const [dialog, setDialog] = useState(false);

    const form = useForm({ ...EMPTY });

    const openAdd = () => { form.setData({ ...EMPTY }); form.clearErrors(); setDialog(true); };
    const submit = () => form.post(url('masters/drug-contraindications'), {
        preserveScroll: true, onSuccess: () => setDialog(false),
    });
    const destroy = (r) => form.transform(() => ({}))
        .delete(url(`masters/drug-contraindications/${r.id}`), { preserveScroll: true });

    const columns = [
        { accessorKey: 'generic', header: 'Generic', cell: ({ getValue }) => <span className="font-medium">{getValue()}</span> },
        { accessorKey: 'condition', header: 'Condition contains', cell: ({ getValue }) => getValue() ?? '—' },
        { accessorKey: 'code', header: 'ICD prefix', cell: ({ getValue }) => <span className="font-mono text-xs">{getValue() ?? '—'}</span> },
        {
            accessorKey: 'severity', header: 'Severity',
            cell: ({ getValue }) => (
                <Badge variant={getValue() === 'major' ? 'destructive' : getValue() === 'moderate' ? 'warning' : 'outline'}>
                    {getValue()}
                </Badge>
            ),
        },
        { accessorKey: 'warning', header: 'Warning', cell: ({ getValue }) => <span className="text-xs text-muted-foreground">{getValue() ?? '—'}</span> },
        ...(canVoid ? [{
            id: 'actions', header: '',
            cell: ({ row }) => (
                <div className="flex justify-end gap-1">
                    <ActionButton size="sm" variant="ghost" onClick={() => destroy(row.original)}><Trash2 className="h-4 w-4 text-red-600" /></ActionButton>
                </div>
            ),
        }] : []),
    ];

    return (
        <AppLayout
            title="Drug Contraindications"
            description="A8.16 — generic × condition rules scanned at prescription time; a match on a current condition flags the line (C-2)."
            breadcrumbs={[{ label: 'Masters' }, { label: 'Drug contraindications' }]}
        >
            <Section title="Contraindication rules" description="The patient’s current conditions (B5.3 problem list) drive the match."
                actions={canCreate && <Button size="sm" onClick={openAdd}><Plus className="h-4 w-4" /> Add rule</Button>}>
                <DataTable columns={columns} data={rows} pageSize={15}
                    searchPlaceholder="Search rules…"
                    empty={{ title: 'No contraindications', description: 'e.g. methotrexate + condition “pregnan” — the Rx signer checks these automatically.' }} />
            </Section>

            <Dialog open={dialog} onOpenChange={setDialog}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Add contraindication</DialogTitle>
                        <DialogDescription>
                            Give a condition substring and/or an ICD prefix — at least one matcher is required.
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Generic" required error={form.errors.generic_name_id}>
                        <SearchableSelect value={form.data.generic_name_id}
                            onChange={(v) => form.setData('generic_name_id', v)}
                            options={genericOptions} placeholder="— generic —" />
                    </FormField>
                    <div className="grid grid-cols-2 gap-3">
                        <FormField label="Condition contains" error={form.errors.condition}
                            hint="e.g. pregnan, asthma, renal">
                            <Input value={form.data.condition} maxLength={100}
                                onChange={(e) => form.setData('condition', e.target.value)} />
                        </FormField>
                        <FormField label="ICD code prefix" error={form.errors.code}
                            hint="e.g. O00, J45">
                            <Input value={form.data.code} maxLength={20}
                                onChange={(e) => form.setData('code', e.target.value.toUpperCase())} />
                        </FormField>
                    </div>
                    <FormField label="Severity" required error={form.errors.severity}
                        hint="major/moderate need an override at signing; minor is advisory only">
                        <SearchableSelect value={form.data.severity}
                            onChange={(v) => form.setData('severity', v)}
                            options={severities.map((s) => ({ value: s, label: s }))} />
                    </FormField>
                    <FormField label="Warning text" error={form.errors.warning}>
                        <Input value={form.data.warning} maxLength={300}
                            onChange={(e) => form.setData('warning', e.target.value)}
                            placeholder="e.g. teratogenic — verify contraception first" />
                    </FormField>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setDialog(false)}>Cancel</Button>
                        <Button onClick={submit}
                            disabled={!form.data.generic_name_id || (!form.data.condition.trim() && !form.data.code.trim())}>
                            Add
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
