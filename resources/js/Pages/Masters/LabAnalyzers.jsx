import { useEffect, useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import { ListChecks, Pencil, Plus, Power, Trash2, X } from 'lucide-react';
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

const EMPTY = { branch_id: '', code: '', name: '', model: '', integration_key_id: '', description: '' };
const MAP_EMPTY = { lab_test_parameter_id: '', analyte_code: '', unit_of_measure_id: '' };

/** A6.10 — the analyzer registry: instruments the B6.10 interface
 *  resolves frames to (by their integration key, else by name).
 *  A6.11 — each row's mappings dialog records the machine's analyte
 *  code per parameter; it wins over the global `analyzer_code`. */
export default function LabAnalyzers({ rows, branchOptions, keyOptions, parameterOptions, unitOptions }) {
    const { can } = usePermissions();
    const canCreate = can('A6.10.create');
    const canEdit = can('A6.10.edit');
    const canVoid = can('A6.10.void');
    const canMap = can('A6.11.create') || can('A6.11.void');
    const [dialog, setDialog] = useState(false);
    const [editing, setEditing] = useState(null);
    const [mapFor, setMapFor] = useState(null);
    const [mapRows, setMapRows] = useState([]);

    const form = useForm({ ...EMPTY });
    const mapForm = useForm({ ...MAP_EMPTY });

    const openAdd = () => { setEditing(null); form.setData({ ...EMPTY }); form.clearErrors(); setDialog(true); };
    const openEdit = (r) => {
        setEditing(r);
        form.setData({
            branch_id: r.branch_id, code: r.code, name: r.name,
            model: r.model ?? '', integration_key_id: r.integration_key_id ?? '',
            description: r.description ?? '',
        });
        form.clearErrors();
        setDialog(true);
    };

    const submit = () => {
        if (editing) {
            form.put(url(`masters/lab-analyzers/${editing.id}`), { preserveScroll: true, onSuccess: () => setDialog(false) });
        } else {
            form.post(url('masters/lab-analyzers'), { preserveScroll: true, onSuccess: () => setDialog(false) });
        }
    };
    const toggle = (r) => form.transform(() => ({}))
        .patch(url(`masters/lab-analyzers/${r.id}/status`), { preserveScroll: true });
    const destroy = (r) => form.transform(() => ({}))
        .delete(url(`masters/lab-analyzers/${r.id}`), { preserveScroll: true });

    // —— A6.11 mappings dialog ——
    useEffect(() => {
        if (!mapFor) { setMapRows([]); return; }
        let live = true;
        fetch(url(`masters/lab-analyzers/${mapFor.id}/mappings`), { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then((r) => r.json())
            .then((data) => { if (live) setMapRows(data); });
        return () => { live = false; };
    }, [mapFor?.id, mapFor?.mappings]);

    const openMappings = (r) => { setMapFor(r); mapForm.setData({ ...MAP_EMPTY }); mapForm.clearErrors(); };
    const addMapping = () => {
        mapForm.post(url(`masters/lab-analyzers/${mapFor.id}/mappings`), {
            preserveScroll: true,
            onSuccess: () => { mapForm.setData({ ...MAP_EMPTY }); },
        });
    };
    const dropMapping = (m) => {
        router.delete(url(`masters/lab-analyzers/${mapFor.id}/mappings/${m.id}`), { preserveScroll: true });
    };

    const columns = [
        { accessorKey: 'branch', header: 'Facility' },
        { accessorKey: 'code', header: 'Code', cell: ({ getValue }) => <span className="font-mono text-xs">{getValue()}</span> },
        { accessorKey: 'name', header: 'Analyzer', cell: ({ getValue }) => <span className="font-medium">{getValue()}</span> },
        { accessorKey: 'model', header: 'Model' },
        { accessorKey: 'integration_key', header: 'Integration key', cell: ({ getValue }) => getValue() ?? '—' },
        { accessorKey: 'mappings', header: 'Mappings', cell: ({ getValue }) => <span className="tabular-nums">{getValue()}</span> },
        { accessorKey: 'frames', header: 'Frames', cell: ({ getValue }) => <span className="tabular-nums">{getValue()}</span> },
        {
            accessorKey: 'active', header: 'Status',
            cell: ({ row }) => row.original.deleted
                ? <Badge variant="secondary">removed</Badge>
                : <Badge variant={row.original.active ? 'success' : 'secondary'}>{row.original.active ? 'active' : 'off'}</Badge>,
        },
        ...((canEdit || canVoid || canMap) ? [{
            id: 'actions', header: '',
            cell: ({ row }) => row.original.deleted ? null : (
                <div className="flex justify-end gap-1">
                    {canMap && (
                        <ActionButton size="sm" variant="ghost" title="Analyte mappings"
                            onClick={() => openMappings(row.original)}><ListChecks className="h-4 w-4" /></ActionButton>
                    )}
                    {canEdit && (
                        <>
                            <ActionButton size="sm" variant="ghost" onClick={() => openEdit(row.original)}><Pencil className="h-4 w-4" /></ActionButton>
                            <ActionButton size="sm" variant="ghost" onClick={() => toggle(row.original)}><Power className="h-4 w-4" /></ActionButton>
                        </>
                    )}
                    {canVoid && <ActionButton size="sm" variant="ghost" onClick={() => destroy(row.original)}><Trash2 className="h-4 w-4 text-red-600" /></ActionButton>}
                </div>
            ),
        }] : []),
    ];

    return (
        <AppLayout
            title="Lab Analyzers"
            description="A6.10 — the instrument registry: frames resolve to a row by integration key or name; per-analyzer mappings ride inside."
            breadcrumbs={[{ label: 'Masters' }, { label: 'Lab analyzers' }]}
        >
            <Section title="Analyzers" description="Each instrument is branch-owned; link the integration key its frames authenticate with."
                actions={canCreate && <Button size="sm" onClick={openAdd}><Plus className="h-4 w-4" /> Add analyzer</Button>}>
                <DataTable columns={columns} data={rows} pageSize={15}
                    searchPlaceholder="Search analyzers…"
                    emptyTitle="No analyzers" emptyDescription="Register each bench instrument — its frames then resolve to a known machine." />
            </Section>

            <Dialog open={dialog} onOpenChange={setDialog}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{editing ? 'Edit' : 'Add'} analyzer</DialogTitle>
                        <DialogDescription>e.g. facility “Main”, code CHEM-1, name “Cobas c111”.</DialogDescription>
                    </DialogHeader>
                    <div className="grid grid-cols-2 gap-3">
                        <FormField label="Facility" required error={form.errors.branch_id}>
                            <SearchableSelect value={form.data.branch_id}
                                onChange={(v) => form.setData('branch_id', v)}
                                options={branchOptions} placeholder="— facility —" />
                        </FormField>
                        <FormField label="Integration key" error={form.errors.integration_key_id}
                            hint="The credential its frames post with — resolves them automatically">
                            <SearchableSelect value={form.data.integration_key_id}
                                onChange={(v) => form.setData('integration_key_id', v)}
                                options={keyOptions} placeholder="— none —" />
                        </FormField>
                    </div>
                    <div className="grid grid-cols-3 gap-3">
                        <FormField label="Code" required error={form.errors.code}>
                            <Input value={form.data.code} maxLength={30}
                                onChange={(e) => form.setData('code', e.target.value.toUpperCase())} />
                        </FormField>
                        <FormField label="Name" required error={form.errors.name}
                            hint="Frames also match on this exact name">
                            <Input value={form.data.name} maxLength={100}
                                onChange={(e) => form.setData('name', e.target.value)} />
                        </FormField>
                        <FormField label="Model" error={form.errors.model}>
                            <Input value={form.data.model} maxLength={100}
                                onChange={(e) => form.setData('model', e.target.value)} />
                        </FormField>
                    </div>
                    <FormField label="Description" error={form.errors.description}>
                        <Input value={form.data.description} maxLength={300}
                            onChange={(e) => form.setData('description', e.target.value)} />
                    </FormField>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setDialog(false)}>Cancel</Button>
                        <Button onClick={submit}
                            disabled={!form.data.branch_id || !form.data.code.trim() || !form.data.name.trim()}>
                            {editing ? 'Save' : 'Add'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={!!mapFor} onOpenChange={(v) => !v && setMapFor(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Analyte mappings — {mapFor?.name}</DialogTitle>
                        <DialogDescription>The machine's code per parameter — wins over the parameter's global analyzer code when its frames map.</DialogDescription>
                    </DialogHeader>
                    <div className="space-y-2">
                        {mapRows.length === 0 && (
                            <p className="text-sm text-muted-foreground">No mappings — frames fall back to each parameter's analyzer code.</p>
                        )}
                        {mapRows.map((m) => (
                            <div key={m.id} className="flex items-center justify-between rounded-md border px-3 py-1.5 text-sm">
                                <span>
                                    <span className="font-mono text-xs">{m.analyte_code}</span>
                                    <span className="mx-2 text-muted-foreground">→</span>
                                    {m.parameter} <span className="text-muted-foreground">({m.parameter_code})</span>
                                    {m.unit && <Badge variant="outline" className="ml-2">{m.unit}</Badge>}
                                </span>
                                {can('A6.11.void') && (
                                    <ActionButton size="sm" variant="ghost" onClick={() => dropMapping(m)}>
                                        <X className="h-4 w-4" />
                                    </ActionButton>
                                )}
                            </div>
                        ))}
                    </div>
                    {can('A6.11.create') && (
                        <div className="grid grid-cols-[1fr_7rem_7rem_auto] items-end gap-2">
                            <FormField label="Parameter" required error={mapForm.errors.lab_test_parameter_id}>
                                <SearchableSelect value={mapForm.data.lab_test_parameter_id}
                                    onChange={(v) => mapForm.setData('lab_test_parameter_id', v)}
                                    options={parameterOptions} placeholder="— parameter —" />
                            </FormField>
                            <FormField label="Analyte code" required error={mapForm.errors.analyte_code}>
                                <Input value={mapForm.data.analyte_code} maxLength={40}
                                    onChange={(e) => mapForm.setData('analyte_code', e.target.value.toUpperCase())} />
                            </FormField>
                            <FormField label="Frame unit" error={mapForm.errors.unit_of_measure_id}>
                                <SearchableSelect value={mapForm.data.unit_of_measure_id}
                                    onChange={(v) => mapForm.setData('unit_of_measure_id', v)}
                                    options={unitOptions} placeholder="—" />
                            </FormField>
                            <Button onClick={addMapping}
                                disabled={!mapForm.data.lab_test_parameter_id || !mapForm.data.analyte_code.trim()}>
                                <Plus className="h-4 w-4" />
                            </Button>
                        </div>
                    )}
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setMapFor(null)}>Close</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
