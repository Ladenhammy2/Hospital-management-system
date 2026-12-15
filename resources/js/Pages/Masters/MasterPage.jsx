import { useRef, useState } from 'react';
import { Link, router, useForm } from '@inertiajs/react';
import {
    Ban,
    Download,
    Pencil,
    Plus,
    RotateCcw,
    Trash2,
    Upload,
} from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { DataTable } from '@/src/components/data-display/data-table';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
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
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/src/components/ui/tooltips';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDateTime } from '@/src/lib/formatters';
import { cn } from '@/src/lib/utils';

const selectClass =
    'flex h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-sm transition-colors focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-50';

function ActionButton({ label, onClick, href, destructive, children }) {
    const cls = cn(
        'inline-flex h-8 w-8 items-center justify-center rounded-md border border-input bg-white text-muted-foreground shadow-sm transition-colors hover:bg-gray-50 hover:text-foreground',
        destructive && 'text-destructive hover:bg-destructive/10'
    );
    const control = href ? (
        <Link href={href} className={cls} aria-label={label}>{children}</Link>
    ) : (
        <button type="button" onClick={onClick} className={cls} aria-label={label}>{children}</button>
    );

    return (
        <Tooltip delayDuration={0}>
            <TooltipTrigger asChild>{control}</TooltipTrigger>
            <TooltipContent>{label}</TooltipContent>
        </Tooltip>
    );
}

function csrfToken() {
    const match = document.cookie.match(/XSRF-TOKEN=([^;]+)/);
    return match ? decodeURIComponent(match[1]) : '';
}

const route = (tpl, id) => tpl.replace('__ID__', id);

/**
 * THE shared master page — every A-x master renders through this so
 * list, form, deactivate, import/export and audit behaviour stay
 * identical (project rule: shared components only).
 * meta.fields: [{name,label,type:'text'|'number'|'textarea'|'select'|'checkbox',
 *   required,hint,placeholder,span:'half'|'full'|'inline',optionsKey}]
 * meta.columns: [{key,header,type:'text'|'boolean'}]
 */
export default function MasterPage({ meta, rows, branchOptions, ...props }) {
    const { can } = usePermissions();
    const key = meta.pageKey;
    const canEdit = can(`${key}.edit`);
    const canVoid = can(`${key}.void`);

    const [statusFilter, setStatusFilter] = useState('all');
    const [dialog, setDialog] = useState(null);
    const [deleting, setDeleting] = useState(null);
    const [importOpen, setImportOpen] = useState(false);
    const [importRows, setImportRows] = useState(null);
    const [importBusy, setImportBusy] = useState(false);
    const [importError, setImportError] = useState(null);
    const fileRef = useRef(null);

    const extraFields = meta.fields ?? [];
    const extraDefaults = Object.fromEntries(
        extraFields.map((f) => [f.name, f.type === 'checkbox' ? false : ''])
    );
    const emptyForm = {
        code: '', name: '', description: '', display_order: '',
        active: true, facility_ids: [], ...extraDefaults,
    };

    const form = useForm({ ...emptyForm });
    form.transform((data) => ({
        ...data,
        display_order: data.display_order === '' ? null : data.display_order,
        ...Object.fromEntries(
            extraFields
                .filter((f) => f.type === 'select' || f.type === 'number')
                .map((f) => [f.name, data[f.name] === '' ? null : data[f.name]])
        ),
    }));

    const openCreate = () => {
        form.setData({ ...emptyForm });
        form.clearErrors();
        setDialog({ mode: 'create' });
    };

    const openEdit = (row) => {
        form.setData({
            ...emptyForm,
            code: row.code, name: row.name,
            description: row.description ?? '',
            display_order: row.display_order ?? '',
            active: row.active, facility_ids: row.facility_ids,
            ...Object.fromEntries(
                extraFields.map((f) => [
                    f.name,
                    f.type === 'checkbox' ? Boolean(row[f.name]) : (row[f.name] ?? ''),
                ])
            ),
        });
        form.clearErrors();
        setDialog({ mode: 'edit', row });
    };

    const submit = () => {
        const options = { preserveScroll: true, onSuccess: () => setDialog(null) };
        if (dialog.mode === 'create') {
            form.post(meta.routes.store, options);
        } else {
            form.put(route(meta.routes.update, dialog.row.id), options);
        }
    };

    const toggleStatus = (row) =>
        router.patch(route(meta.routes.status, row.id), {}, { preserveScroll: true });

    const restore = (row) =>
        router.patch(route(meta.routes.restore, row.id), {}, { preserveScroll: true });

    const destroy = () =>
        router.delete(route(meta.routes.destroy, deleting.id), {
            onFinish: () => setDeleting(null),
        });

    const submitImport = (dryRun) => {
        const file = fileRef.current?.files?.[0];
        if (!file) { setImportError('Choose a CSV file first.'); return; }

        const body = new FormData();
        body.append('file', file);
        body.append('dry_run', dryRun ? '1' : '0');

        setImportBusy(true);
        setImportError(null);
        fetch(meta.routes.import, {
            method: 'POST',
            headers: { 'X-XSRF-TOKEN': csrfToken(), Accept: 'application/json' },
            body,
        })
            .then(async (res) => {
                const json = await res.json();
                if (!res.ok) {
                    setImportError(json.message ?? 'Import failed.');
                    if (json.rows) setImportRows(json.rows);
                    return;
                }
                if (dryRun) {
                    setImportRows(json.rows);
                } else {
                    setImportOpen(false);
                    setImportRows(null);
                    if (fileRef.current) fileRef.current.value = '';
                    router.reload({ only: ['rows'] });
                }
            })
            .catch(() => setImportError('Import request failed.'))
            .finally(() => setImportBusy(false));
    };

    const toggleFacility = (id) =>
        form.setData('facility_ids',
            form.data.facility_ids.includes(id)
                ? form.data.facility_ids.filter((f) => f !== id)
                : [...form.data.facility_ids, id]);

    const fieldControl = (f) => {
        const error = form.errors[f.name];
        const common = { value: form.data[f.name], disabled: form.processing };

        if (f.type === 'select') {
            return (
                <FormField key={f.name} label={f.label} required={f.required} error={error} hint={f.hint} className={f.span === 'full' ? 'col-span-2' : undefined}>
                    <select
                        className={selectClass}
                        value={common.value}
                        onChange={(e) => form.setData(f.name, e.target.value)}
                    >
                        <option value="">—</option>
                        {(props[f.optionsKey] ?? []).map((o) => (
                            <option key={o.id} value={o.id}>{o.name}</option>
                        ))}
                    </select>
                </FormField>
            );
        }

        if (f.type === 'checkbox') {
            return (
                <FormField key={f.name} label={f.label} error={error} className={f.span === 'full' ? 'col-span-2' : undefined}>
                    <label className="flex h-9 items-center gap-2 text-sm">
                        <input
                            type="checkbox"
                            className="h-4 w-4 rounded border-input text-[#0d6b58] focus:ring-[#0d6b58]"
                            checked={Boolean(form.data[f.name])}
                            onChange={(e) => form.setData(f.name, e.target.checked)}
                        />
                        {f.hint ?? f.label}
                    </label>
                </FormField>
            );
        }

        if (f.type === 'textarea') {
            return (
                <FormField key={f.name} label={f.label} required={f.required} error={error} hint={f.hint} className={f.span === 'full' ? 'col-span-2' : undefined}>
                    <textarea
                        className={cn(selectClass, 'h-auto min-h-[72px] py-2')}
                        value={common.value}
                        onChange={(e) => form.setData(f.name, e.target.value)}
                    />
                </FormField>
            );
        }

        return (
            <FormField key={f.name} label={f.label} required={f.required} error={error} hint={f.hint} className={f.span === 'full' ? 'col-span-2' : undefined}>
                <Input
                    type={f.type === 'number' ? 'number' : 'text'}
                    min={f.type === 'number' ? '0' : undefined}
                    value={common.value}
                    placeholder={f.placeholder}
                    onChange={(e) => form.setData(f.name, e.target.value)}
                />
            </FormField>
        );
    };

    const filtered = rows.filter((r) => {
        if (statusFilter === 'active') return r.active && !r.deleted_at;
        if (statusFilter === 'inactive') return !r.active && !r.deleted_at;
        return true;
    });

    const columns = [
        { accessorKey: 'code', header: 'Code' },
        ...(meta.columns ?? []).map((c) => ({
            accessorKey: c.key,
            header: c.header,
            cell: ({ getValue }) => {
                const v = getValue();
                if (c.type === 'boolean') {
                    return v ? <Badge variant="secondary">Yes</Badge> : <span className="text-muted-foreground">—</span>;
                }
                return v ?? <span className="text-muted-foreground">—</span>;
            },
        })),
        {
            accessorKey: 'name',
            header: 'Name',
            cell: ({ row }) => (
                <div className={cn(row.original.deleted_at && 'opacity-50')}>
                    <div className="font-medium">{row.original.name}</div>
                    {row.original.description && (
                        <div className="text-xs text-muted-foreground">{row.original.description}</div>
                    )}
                </div>
            ),
        },
        {
            accessorKey: 'facilities',
            header: 'Facilities',
            enableSorting: false,
            cell: ({ row }) =>
                row.original.facilities.length ? (
                    <div className="flex flex-wrap gap-1">
                        {row.original.facilities.map((f) => (
                            <Badge key={f} variant="outline">{f}</Badge>
                        ))}
                    </div>
                ) : (
                    <span className="text-muted-foreground">All facilities</span>
                ),
        },
        { accessorKey: 'display_order', header: 'Order', cell: ({ getValue }) => getValue() ?? '—' },
        {
            accessorKey: 'active',
            header: 'Status',
            cell: ({ row }) =>
                row.original.deleted_at ? (
                    <Badge variant="destructive">deleted</Badge>
                ) : (
                    <Badge variant={row.original.active ? 'success' : 'secondary'}>
                        {row.original.active ? 'Active' : 'Inactive'}
                    </Badge>
                ),
        },
        {
            accessorKey: 'updated_at',
            header: 'Updated',
            cell: ({ getValue }) => (getValue() ? formatDateTime(getValue()) : '—'),
        },
        {
            id: 'actions',
            header: 'Actions',
            enableSorting: false,
            cell: ({ row }) => {
                const r = row.original;
                return (
                    <div className="flex items-center gap-1">
                        {!r.deleted_at && canEdit && (
                            <ActionButton label="Edit" onClick={() => openEdit(r)}>
                                <Pencil className="h-4 w-4" />
                            </ActionButton>
                        )}
                        {!r.deleted_at && canEdit && (
                            r.active ? (
                                <ActionButton label="Deactivate" destructive onClick={() => toggleStatus(r)}>
                                    <Ban className="h-4 w-4" />
                                </ActionButton>
                            ) : (
                                <ActionButton label="Activate" onClick={() => toggleStatus(r)}>
                                    <RotateCcw className="h-4 w-4" />
                                </ActionButton>
                            )
                        )}
                        {canVoid && (
                            r.deleted_at ? (
                                <ActionButton label="Restore" onClick={() => restore(r)}>
                                    <RotateCcw className="h-4 w-4" />
                                </ActionButton>
                            ) : (
                                <ActionButton label="Delete" destructive onClick={() => setDeleting(r)}>
                                    <Trash2 className="h-4 w-4" />
                                </ActionButton>
                            )
                        )}
                    </div>
                );
            },
        },
    ];

    return (
        <AppLayout
            title={meta.title}
            description={meta.description}
            breadcrumbs={[{ label: 'Masters' }, { label: meta.title }]}
            actions={
                <div className="flex items-center gap-2">
                    {can(`${key}.export`) && (
                        <Button variant="outline" asChild>
                            <a href={meta.routes.export}>
                                <Download className="h-4 w-4" /> Export CSV
                            </a>
                        </Button>
                    )}
                    {can(`${key}.create`) && (
                        <>
                            <Button variant="outline" onClick={() => { setImportRows(null); setImportError(null); setImportOpen(true); }}>
                                <Upload className="h-4 w-4" /> Import CSV
                            </Button>
                            <Button onClick={openCreate}>
                                <Plus className="h-4 w-4" /> New {meta.singular.toLowerCase()}
                            </Button>
                        </>
                    )}
                </div>
            }
        >
            <DataTable
                columns={columns}
                data={filtered}
                searchPlaceholder="Search code or name…"
                emptyTitle={`No ${meta.singular.toLowerCase()} rows found`}
                toolbar={
                    <select
                        className={cn(selectClass, 'w-36')}
                        value={statusFilter}
                        onChange={(e) => setStatusFilter(e.target.value)}
                    >
                        <option value="all">All statuses</option>
                        <option value="active">Active</option>
                        <option value="inactive">Inactive</option>
                    </select>
                }
            />

            {/* Create / edit */}
            <Dialog open={Boolean(dialog)} onOpenChange={(open) => !open && setDialog(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{dialog?.mode === 'edit' ? `Edit ${dialog.row.name}` : `New ${meta.singular.toLowerCase()}`}</DialogTitle>
                        <DialogDescription>
                            Code and name must be unique within the company.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid grid-cols-2 gap-4">
                        <FormField label="Code" required error={form.errors.code} hint="Short unique code for imports and reports">
                            <Input value={form.data.code} onChange={(e) => form.setData('code', e.target.value)} />
                        </FormField>
                        {extraFields.filter((f) => f.span === 'half').map(fieldControl)}
                        <FormField label="Name" required error={form.errors.name} className="col-span-2">
                            <Input value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} />
                        </FormField>
                        <FormField label="Description" error={form.errors.description} className="col-span-2">
                            <textarea
                                className={cn(selectClass, 'h-auto min-h-[72px] py-2')}
                                value={form.data.description}
                                onChange={(e) => form.setData('description', e.target.value)}
                            />
                        </FormField>
                        {extraFields.filter((f) => f.span === 'full').map(fieldControl)}
                        <FormField label="Display order" error={form.errors.display_order} hint="Controls sort order in dropdowns">
                            <Input type="number" min="0" value={form.data.display_order} onChange={(e) => form.setData('display_order', e.target.value)} />
                        </FormField>
                        <FormField label="Active" error={form.errors.active}>
                            <label className="flex h-9 items-center gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    className="h-4 w-4 rounded border-input text-[#0d6b58] focus:ring-[#0d6b58]"
                                    checked={form.data.active}
                                    onChange={(e) => form.setData('active', e.target.checked)}
                                />
                                Available on new records
                            </label>
                        </FormField>
                        {extraFields.filter((f) => f.span === 'inline').map(fieldControl)}
                        <FormField label="Facility scope" error={form.errors.facility_ids} hint="Leave blank for all facilities" className="col-span-2">
                            <div className="flex flex-wrap gap-2">
                                {branchOptions.map((b) => (
                                    <label key={b.id} className="flex items-center gap-2 rounded-md border px-3 py-2 text-sm">
                                        <input
                                            type="checkbox"
                                            className="h-4 w-4 rounded border-input text-[#0d6b58] focus:ring-[#0d6b58]"
                                            checked={form.data.facility_ids.includes(b.id)}
                                            onChange={() => toggleFacility(b.id)}
                                        />
                                        {b.name}
                                    </label>
                                ))}
                                {!branchOptions.length && (
                                    <span className="text-sm text-muted-foreground">No facilities configured — applies everywhere.</span>
                                )}
                            </div>
                        </FormField>
                    </div>

                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDialog(null)}>Cancel</Button>
                        <Button onClick={submit} disabled={form.processing}>
                            {dialog?.mode === 'edit' ? 'Save changes' : `Create ${meta.singular.toLowerCase()}`}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Delete confirm */}
            <Dialog open={Boolean(deleting)} onOpenChange={(open) => !open && setDeleting(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Delete {deleting?.name}?</DialogTitle>
                        <DialogDescription>
                            Soft-deleted — the row disappears from dropdowns but stays for audit history.
                            A row that is referenced by records cannot be deleted; deactivate it instead.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDeleting(null)}>Cancel</Button>
                        <Button variant="destructive" onClick={destroy}>Delete</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* CSV import with row-by-row preview */}
            <Dialog open={importOpen} onOpenChange={(open) => { if (!open) { setImportOpen(false); setImportRows(null); setImportError(null); } }}>
                <DialogContent className="max-w-2xl">
                    <DialogHeader>
                        <DialogTitle>Import {meta.singular.toLowerCase()} rows from CSV</DialogTitle>
                        <DialogDescription>
                            Columns: {meta.importColumns}
                            {' '}(facilities = facility names separated by ; — optional).
                        </DialogDescription>
                    </DialogHeader>

                    <div className="space-y-3">
                        <input ref={fileRef} type="file" accept=".csv,text/csv" className="text-sm" />
                        {importError && <p className="text-sm font-medium text-destructive">{importError}</p>}

                        {importRows && (
                            <div className="max-h-72 overflow-y-auto rounded-md border">
                                <table className="w-full text-sm">
                                    <thead className="bg-muted/50 text-left text-xs uppercase text-muted-foreground">
                                        <tr>
                                            <th className="px-3 py-2">Line</th>
                                            <th className="px-3 py-2">Code</th>
                                            <th className="px-3 py-2">Name</th>
                                            <th className="px-3 py-2">Result</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {importRows.map((r) => (
                                            <tr key={r.line} className="border-t">
                                                <td className="px-3 py-1.5">{r.line}</td>
                                                <td className="px-3 py-1.5">{r.code}</td>
                                                <td className="px-3 py-1.5">{r.name}</td>
                                                <td className="px-3 py-1.5">
                                                    {r.valid
                                                        ? <Badge variant="success">ok</Badge>
                                                        : <span className="text-xs text-destructive">{r.errors.join(' ')}</span>}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </div>

                    <DialogFooter>
                        <Button variant="outline" onClick={() => setImportOpen(false)}>Cancel</Button>
                        <Button variant="outline" onClick={() => submitImport(true)} disabled={importBusy}>
                            Validate file
                        </Button>
                        <Button
                            onClick={() => submitImport(false)}
                            disabled={importBusy || !importRows || importRows.some((r) => !r.valid)}
                        >
                            Import {importRows ? `${importRows.filter((r) => r.valid).length} row(s)` : ''}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
