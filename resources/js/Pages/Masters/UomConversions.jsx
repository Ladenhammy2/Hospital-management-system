import { useState } from 'react';
import { useForm } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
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

/** A8.12 — pack↔unit conversions per drug (1 box = 30 tabs). The
 *  unit vocabulary itself lives on the shared A6.6 units-of-measure
 *  master; the drug's stock-keeping unit is set on the drug form. */
export default function UomConversions({ rows, drugOptions, uomOptions }) {
    const { can } = usePermissions();
    const canCreate = can('A8.12.create');
    const canVoid = can('A8.12.void');
    const [dialog, setDialog] = useState(false);

    const form = useForm({ drug_id: '', uom_id: '', factor: '' });

    const selectedDrug = drugOptions.find((d) => String(d.id) === String(form.data.drug_id));
    const openAdd = () => { form.setData({ drug_id: '', uom_id: '', factor: '' }); form.clearErrors(); setDialog(true); };
    const submit = () => form.post(url('masters/uom-conversions'), {
        preserveScroll: true, onSuccess: () => setDialog(false),
    });
    const destroy = (r) => form.transform(() => ({}))
        .delete(url(`masters/uom-conversions/${r.id}`), { preserveScroll: true });

    const columns = [
        { accessorKey: 'drug', header: 'Drug' },
        {
            id: 'rule', header: 'Conversion',
            cell: ({ row }) => (
                <span>
                    1 {row.original.uom} = <span className="font-medium tabular-nums">{row.original.factor}</span> {row.original.base_uom}
                </span>
            ),
        },
        { accessorKey: 'uom', header: 'Pack unit' },
        { accessorKey: 'base_uom', header: 'Stock unit' },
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
            title="Drug UoM Conversions"
            description="A8.12 — how pack and outer units convert into each drug's stock-keeping unit, for stock math."
            breadcrumbs={[{ label: 'Masters' }, { label: 'UoM conversions' }]}
        >
            <Section title="Conversions" description="Stock math resolves through these factors — a drug with no stock-keeping unit can't carry conversions."
                actions={canCreate && <Button size="sm" onClick={openAdd}><Plus className="h-4 w-4" /> Add conversion</Button>}>
                <DataTable columns={columns} data={rows} pageSize={15}
                    searchPlaceholder="Search conversions…"
                    empty={{ title: 'No conversions', description: 'Set a stock-keeping unit on the drug, then map its pack units here.' }} />
            </Section>

            <Dialog open={dialog} onOpenChange={setDialog}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Add conversion</DialogTitle>
                        <DialogDescription>
                            e.g. drug "Amoxicillin 250mg cap" with stock unit "tab": 1 box = 30.
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Drug" required error={form.errors.drug_id}>
                        <SearchableSelect value={form.data.drug_id}
                            onChange={(v) => form.setData('drug_id', v)}
                            options={drugOptions} placeholder="— drug (must have a stock unit) —" />
                    </FormField>
                    {selectedDrug && (
                        <p className="text-xs text-muted-foreground">Stock-keeping unit: <span className="font-medium">{selectedDrug.base_uom}</span></p>
                    )}
                    <div className="grid grid-cols-2 gap-3">
                        <FormField label="Pack unit" required error={form.errors.uom_id}>
                            <SearchableSelect value={form.data.uom_id}
                                onChange={(v) => form.setData('uom_id', v)}
                                options={uomOptions} placeholder="— unit —" />
                        </FormField>
                        <FormField label="Factor" required error={form.errors.factor}
                            hint={selectedDrug ? `1 pack = this many ${selectedDrug.base_uom}` : 'Base units per pack unit'}>
                            <Input type="number" step="any" min="0" value={form.data.factor}
                                onChange={(e) => form.setData('factor', e.target.value)} />
                        </FormField>
                    </div>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setDialog(false)}>Cancel</Button>
                        <Button onClick={submit}
                            disabled={!form.data.drug_id || !form.data.uom_id || !(parseFloat(form.data.factor) > 0)}>
                            Add
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
