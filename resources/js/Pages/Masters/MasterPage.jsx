import { useRef, useState } from 'react';
import { Link, router, useForm } from '@inertiajs/react';
import {
    Ban,
    ChevronRight,
    Download,
    History,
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
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { FormField } from '@/src/components/ui/forms';
import { Input } from '@/src/components/ui/inputs';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/src/components/ui/tooltips';
import { useNotifications } from '@/src/hooks/use-notifications';
import { usePermissions } from '@/src/hooks/use-permissions';
import { TAG_COLOURS } from '@/src/lib/constants';
import { formatCurrency, formatDateTime } from '@/src/lib/formatters';
import { cn } from '@/src/lib/utils';

const selectClass =
    'flex h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-sm transition-colors focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-50';

/** Whitelisted icons for meta.rowActions entries — extend as masters
 *  add row links. */
const ROW_ACTION_ICONS = { history: History };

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
 * meta.fields: [{name,label,type:'text'|'number'|'textarea'|'select'|'checkbox'|'multiselect',
 *   required,hint,placeholder,span:'half'|'full'|'inline',optionsKey,options:[{id,name}]}]
 * meta.columns: [{key,header,type:'text'|'boolean'|'level'|'colour'}]
 */
export default function MasterPage({ meta, rows, branchOptions, ...props }) {
    const { can } = usePermissions();
    const key = meta.pageKey;
    const canEdit = can(`${key}.edit`);
    const canVoid = can(`${key}.void`);
    const notifications = useNotifications();

    const [statusFilter, setStatusFilter] = useState('all');
    const [dialog, setDialog] = useState(null);
    const [deleting, setDeleting] = useState(null);
    // Tree masters (A4.11 locations): '' = browse a node, 'all' = flat,
    // a level name = flat list of that level.
    const [node, setNode] = useState(null);
    const [levelFilter, setLevelFilter] = useState('');
    const [cascadeChain, setCascadeChain] = useState([]);
    const [importOpen, setImportOpen] = useState(false);
    const [importRows, setImportRows] = useState(null);
    const [importBusy, setImportBusy] = useState(false);
    const fileRef = useRef(null);

    const extraFields = meta.fields ?? [];
    // createOnly/editOnly fields render only in the matching dialog mode.
    const visibleFields = extraFields.filter((f) =>
        dialog?.mode === 'edit' ? !f.createOnly : !f.editOnly);
    const tree = meta.tree; // {levels, parentKey, levelField} — hierarchical masters
    const extraDefaults = Object.fromEntries(
        extraFields.map((f) => [
            f.name,
            f.type === 'checkbox' ? Boolean(f.default) : (f.type === 'multiselect' ? [] : ''),
        ])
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
                .filter((f) => ['select', 'cascade', 'number', 'date', 'time'].includes(f.type))
                .map((f) => [f.name, data[f.name] === '' ? null : data[f.name]])
        ),
    }));

    const openCreate = () => {
        form.setData({ ...emptyForm });
        setCascadeChain([]);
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
                    f.type === 'checkbox' ? Boolean(row[f.name])
                        : f.type === 'multiselect' ? (row[f.name] ?? [])
                        : (row[f.name] ?? ''),
                ])
            ),
        });
        setCascadeChain((row.ancestors ?? []).map((a) => a.id));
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
        if (!file) { notifications.error('Choose a CSV file first.'); return; }

        const body = new FormData();
        body.append('file', file);
        body.append('dry_run', dryRun ? '1' : '0');

        setImportBusy(true);


        fetch(meta.routes.import, {
            method: 'POST',
            headers: { 'X-XSRF-TOKEN': csrfToken(), Accept: 'application/json' },
            body,
        })
            .then(async (res) => {
                const json = await res.json();
                if (!res.ok) {
                    notifications.error(json.message ?? 'Import failed.');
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
            .catch(() => notifications.error('Import request failed.'))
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

        if (f.type === 'cascade') {
            // Cascading parent picker: level select first, then one
            // select per ancestor level down to the parent. Options
            // come from `rows` — already the full tree listing.
            const levels = tree?.levels ?? [];
            const levelField = tree?.levelField ?? 'level';
            const parentKey = tree?.parentKey ?? f.name;
            const depth = levels.indexOf(form.data[levelField]);
            const exclude = new Set(
                dialog?.mode === 'edit'
                    ? [dialog.row.id, ...rows
                        .filter((r) => (r.ancestors ?? []).some((a) => a.id === dialog.row.id))
                        .map((r) => r.id)]
                    : []
            );

            return (
                <FormField key={f.name} label={f.label} required={f.required} error={error} hint={f.hint} className={f.span === 'full' ? 'sm:col-span-2' : undefined}>
                    <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                        {Array.from({ length: Math.max(depth, 0) }, (_, i) => {
                            const opts = rows.filter((r) =>
                                !r.deleted_at && !exclude.has(r.id)
                                && r[levelField] === levels[i]
                                && (i === 0 ? !r[parentKey] : String(r[parentKey]) === String(cascadeChain[i - 1]))
                            );
                            return (
                                <SearchableSelect
                                    key={i}
                                    value={cascadeChain[i] ?? ''}
                                    placeholder={`— ${levels[i][0].toUpperCase() + levels[i].slice(1)} —`}
                                    onChange={(raw) => {
                                        const v = raw ? Number(raw) : null;
                                        setCascadeChain([...cascadeChain.slice(0, i), ...(v ? [v] : [])]);
                                        form.setData(f.name, i === depth - 1 ? v : null);
                                    }}
                                    options={opts}
                                />
                            );
                        })}
                        {depth <= 0 && (
                            <span className="sm:col-span-2 text-xs text-muted-foreground">
                                Choose a level first — the parent chain appears here.
                            </span>
                        )}
                    </div>
                </FormField>
            );
        }

        if (f.type === 'select') {
            // dependsOn: child options filter to rows whose matchKey
            // equals the parent field's value (e.g. specialty → sub).
            const options = (f.options ?? props[f.optionsKey] ?? [])
                .filter((o) => !(f.dependsOn && form.data[f.dependsOn])
                    || String(o[f.matchKey ?? 'parent_id']) === String(form.data[f.dependsOn]));
            return (
                <FormField key={f.name} label={f.label} required={f.required} error={error} hint={f.hint} className={f.span === 'full' ? 'sm:col-span-2' : undefined}>
                    <SearchableSelect
                        value={common.value}
                        disabled={common.disabled}
                        onChange={(v) => {
                            form.setData(f.name, v);
                            // A changed parent clears stale child selections.
                            meta.fields.forEach((g) => {
                                if (g.dependsOn === f.name) form.setData(g.name, '');
                            });
                            // Changing the level restarts the parent cascade.
                            if (tree && f.name === tree.levelField) {
                                setCascadeChain([]);
                                form.setData(tree.parentKey, null);
                            }
                        }}
                        options={options}
                    />
                </FormField>
            );
        }

        if (f.type === 'multiselect') {
            const options = props[f.optionsKey] ?? [];
            const selected = Array.isArray(form.data[f.name]) ? form.data[f.name] : [];
            const toggle = (id) =>
                form.setData(f.name,
                    selected.includes(id) ? selected.filter((v) => v !== id) : [...selected, id]);
            return (
                <FormField key={f.name} label={f.label} required={f.required} error={error} hint={f.hint} className="sm:col-span-2">
                    <div className="flex flex-wrap gap-2">
                        {/* selectAll — one chip that toggles every option (e.g. "Every day") */}
                        {f.selectAll && options.length > 0 && (
                            <label className="flex items-center gap-2 rounded-md border border-dashed border-[#0d6b58] px-3 py-2 text-sm font-medium">
                                <input
                                    type="checkbox"
                                    className="h-4 w-4 rounded border-input text-[#0d6b58] focus:ring-[#0d6b58]"
                                    checked={selected.length === options.length}
                                    onChange={(e) => form.setData(f.name, e.target.checked ? options.map((o) => o.id) : [])}
                                />
                                {f.selectAll === true ? 'All' : f.selectAll}
                            </label>
                        )}
                        {options.map((o) => (
                            <label key={o.id} className="flex items-center gap-2 rounded-md border px-3 py-2 text-sm">
                                <input
                                    type="checkbox"
                                    className="h-4 w-4 rounded border-input text-[#0d6b58] focus:ring-[#0d6b58]"
                                    checked={selected.includes(o.id)}
                                    onChange={() => toggle(o.id)}
                                />
                                {o.name}
                            </label>
                        ))}
                        {!options.length && (
                            <span className="text-xs text-muted-foreground">No options configured yet.</span>
                        )}
                    </div>
                </FormField>
            );
        }

        if (f.type === 'checkbox') {
            return (
                <FormField key={f.name} label={f.label} error={error} className={f.span === 'full' ? 'sm:col-span-2' : undefined}>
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
                <FormField key={f.name} label={f.label} required={f.required} error={error} hint={f.hint} className={f.span === 'full' ? 'sm:col-span-2' : undefined}>
                    <textarea
                        className={cn(selectClass, 'h-auto min-h-[72px] py-2')}
                        value={common.value}
                        onChange={(e) => form.setData(f.name, e.target.value)}
                    />
                </FormField>
            );
        }

        return (
            <FormField key={f.name} label={f.label} required={f.required} error={error} hint={f.hint} className={f.span === 'full' ? 'sm:col-span-2' : undefined}>
                <Input
                    type={['number', 'date', 'time'].includes(f.type) ? f.type : 'text'}
                    min={f.type === 'number' ? '0' : undefined}
                    step={f.step}
                    value={common.value}
                    placeholder={f.placeholder}
                    onChange={(e) => form.setData(f.name, e.target.value)}
                />
            </FormField>
        );
    };

    const filtered = rows.filter((r) => {
        if (statusFilter === 'active' && !(r.active && !r.deleted_at)) return false;
        if (statusFilter === 'inactive' && (r.active || r.deleted_at)) return false;
        if (tree) {
            if (levelFilter === 'all') return true;
            if (levelFilter) return r[tree.levelField] === levelFilter;
            return (r[tree.parentKey] ?? null) === (node?.id ?? null);
        }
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
                if (c.type === 'level') {
                    return v ? <Badge variant="outline">{v}</Badge> : <span className="text-muted-foreground">—</span>;
                }
                if (c.type === 'money') {
                    return v != null ? formatCurrency(v) : <span className="text-muted-foreground">—</span>;
                }
                if (c.type === 'colour') {
                    return v ? (
                        <span className="inline-flex items-center gap-1.5 text-xs capitalize">
                            <span className={cn('h-2.5 w-2.5 rounded-full', TAG_COLOURS[v] ?? 'bg-gray-300')} />
                            {v}
                        </span>
                    ) : (
                        <span className="text-muted-foreground">—</span>
                    );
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
        ...(tree ? [levelFilter === ''
            ? {
                id: 'children',
                header: 'Children',
                enableSorting: false,
                cell: ({ row }) => (row.original.children_count ?? 0) > 0 ? (
                    <button
                        type="button"
                        className="inline-flex items-center gap-1 text-sm text-[#0d6b58] hover:underline"
                        onClick={() => { setNode(row.original); setStatusFilter('all'); }}
                    >
                        {row.original.children_count} <ChevronRight className="h-3.5 w-3.5" />
                    </button>
                ) : (
                    <span className="text-muted-foreground">—</span>
                ),
            }
            : {
                id: 'path',
                header: 'Path',
                enableSorting: false,
                cell: ({ row }) => (
                    <span className="text-xs text-muted-foreground">
                        {[...(row.original.ancestors ?? []).map((a) => a.name), row.original.name].join(' › ')}
                    </span>
                ),
            }] : []),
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
                        {(meta.rowActions ?? []).map((a) => {
                            const Icon = ROW_ACTION_ICONS[a.icon] ?? History;
                            return !r.deleted_at && (
                                <ActionButton key={a.label} label={a.label} href={route(a.href, r.id)}>
                                    <Icon className="h-4 w-4" />
                                </ActionButton>
                            );
                        })}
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
                            <Button variant="outline" onClick={() => { setImportRows(null); setImportOpen(true); }}>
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
            {tree && levelFilter === '' && (
                <nav className="flex flex-wrap items-center gap-1 text-sm">
                    <button
                        type="button"
                        onClick={() => setNode(null)}
                        className={node ? 'text-[#0d6b58] hover:underline' : 'font-medium'}
                    >
                        All locations
                    </button>
                    {(node?.ancestors ?? []).map((a) => {
                        const target = rows.find((r) => r.id === a.id);
                        return (
                            <span key={a.id} className="flex items-center gap-1">
                                <ChevronRight className="h-3.5 w-3.5 text-muted-foreground" />
                                <button
                                    type="button"
                                    className="text-[#0d6b58] hover:underline"
                                    onClick={() => target && setNode(target)}
                                >
                                    {a.name}
                                </button>
                            </span>
                        );
                    })}
                    {node && (
                        <span className="flex items-center gap-1">
                            <ChevronRight className="h-3.5 w-3.5 text-muted-foreground" />
                            <span className="font-medium">{node.name}</span>
                        </span>
                    )}
                </nav>
            )}

            <DataTable
                columns={columns}
                data={filtered}
                searchPlaceholder="Search code or name…"
                emptyTitle={`No ${meta.singular.toLowerCase()} rows found`}
                toolbar={
                    <>
                        {tree && (
                            <SearchableSelect
                                className="w-40"
                                value={levelFilter}
                                onChange={(v) => setLevelFilter(v)}
                                placeholder="Hierarchy"
                                options={[
                                    { value: 'all', label: 'All levels' },
                                    ...tree.levels.map((l) => ({
                                        value: l,
                                        label: `${l[0].toUpperCase() + l.slice(1)}s`,
                                    })),
                                ]}
                            />
                        )}
                        <SearchableSelect
                            className="w-36"
                            value={statusFilter}
                            onChange={(v) => setStatusFilter(v)}
                            options={[['all', 'All statuses'], ['active', 'Active'], ['inactive', 'Inactive']]}
                        />
                    </>
                }
            />

            {/* Create / edit */}
            <Dialog open={Boolean(dialog)} onOpenChange={(open) => !open && setDialog(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{dialog?.mode === 'edit' ? `Edit ${dialog.row.name}` : `New ${meta.singular.toLowerCase()}`}</DialogTitle>
                        <DialogDescription>
                            {meta.nameOptional
                                ? 'The code must be unique within the company.'
                                : 'Code and name must be unique within the company.'}
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <FormField label="Code" required={!meta.codeAuto} error={form.errors.code}
                            hint={meta.codeAuto ? `Leave blank to auto-generate (e.g. ${meta.codeExample})` : 'Short unique code for imports and reports'}>
                            <Input value={form.data.code} onChange={(e) => form.setData('code', e.target.value)} />
                        </FormField>
                        {visibleFields.filter((f) => f.span === 'half').map(fieldControl)}
                        <FormField label="Name" required={!meta.nameOptional} error={form.errors.name} className="sm:col-span-2"
                            hint={meta.nameOptional ? 'Leave blank to auto-generate a label' : undefined}>
                            <Input value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} />
                        </FormField>
                        <FormField label="Description" error={form.errors.description} className="sm:col-span-2">
                            <textarea
                                className={cn(selectClass, 'h-auto min-h-[72px] py-2')}
                                value={form.data.description}
                                onChange={(e) => form.setData('description', e.target.value)}
                            />
                        </FormField>
                        {visibleFields.filter((f) => f.span === 'full').map(fieldControl)}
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
                        {visibleFields.filter((f) => f.span === 'inline').map(fieldControl)}
                        <FormField label="Facility scope" error={form.errors.facility_ids} hint="Leave blank for all facilities" className="sm:col-span-2">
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
                <DialogContent className="sm:max-w-md">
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
            <Dialog open={importOpen} onOpenChange={(open) => { if (!open) { setImportOpen(false); setImportRows(null); } }}>
                <DialogContent className="sm:max-w-3xl">
                    <DialogHeader>
                        <DialogTitle>Import {meta.singular.toLowerCase()} rows from CSV</DialogTitle>
                        <DialogDescription>
                            Columns: {meta.importColumns}
                            {' '}(facilities = facility names separated by ; — optional).
                        </DialogDescription>
                    </DialogHeader>

                    <div className="space-y-3">
                        <input ref={fileRef} type="file" accept=".csv,text/csv" className="text-sm" />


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
