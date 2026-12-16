import { useState } from 'react';
import { router, useForm, usePage } from '@inertiajs/react';
import { Camera, Download, FileText, Trash2, Upload } from 'lucide-react';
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
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/src/components/ui/tooltips';
import { FormField } from '@/src/components/ui/forms';
import { Input } from '@/src/components/ui/inputs';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

const selectClass =
    'flex h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-sm transition-colors focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring';

function ActionButton({ label, onClick, href, destructive, children }) {
    const cls = cn(
        'inline-flex h-8 w-8 items-center justify-center rounded-md border border-input bg-white text-muted-foreground shadow-sm transition-colors hover:bg-gray-50 hover:text-foreground',
        destructive && 'text-destructive hover:bg-destructive/10'
    );
    return (
        <Tooltip delayDuration={0}>
            <TooltipTrigger asChild>
                {href
                    ? <a href={href} className={cls} aria-label={label}>{children}</a>
                    : <button type="button" onClick={onClick} className={cls} aria-label={label}>{children}</button>}
            </TooltipTrigger>
            <TooltipContent>{label}</TooltipContent>
        </Tooltip>
    );
}

const fmtSize = (bytes) =>
    bytes >= 1048576 ? (bytes / 1048576).toFixed(1) + ' MB'
        : bytes >= 1024 ? (bytes / 1024).toFixed(0) + ' KB'
        : bytes + ' B';

/** B1.7 — patient photo + attached documents. Files are private;
 *  the view/download routes are the only way bytes leave the disk. */
export default function Documents({ patient, documents, docTypes }) {
    const { flash } = usePage().props;
    const { can } = usePermissions();
    const [deleting, setDeleting] = useState(null);

    const photoForm = useForm({ photo: null });
    const docForm = useForm({ file: null, doc_type: '', title: '', notes: '' });
    const [photoKey, setPhotoKey] = useState(0); // bust the cached <img> on replace

    const uploadPhoto = (e) => {
        e.preventDefault();
        photoForm.post(url(`patients/${patient.id}/photo`), {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => { photoForm.reset('photo'); setPhotoKey((k) => k + 1); },
        });
    };

    const uploadDoc = (e) => {
        e.preventDefault();
        docForm.post(url(`patients/${patient.id}/documents`), {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => docForm.reset(),
        });
    };

    const destroy = () =>
        router.delete(url(`patients/${patient.id}/documents/${deleting.id}`), {
            preserveScroll: true,
            onFinish: () => setDeleting(null),
        });

    const columns = [
        {
            accessorKey: 'title',
            header: 'Title',
            cell: ({ row }) => (
                <div>
                    <div className="font-medium">{row.original.title}</div>
                    <div className="text-xs text-muted-foreground">{row.original.original_name}</div>
                </div>
            ),
        },
        { accessorKey: 'type_label', header: 'Type', cell: ({ getValue }) => <Badge variant="secondary">{getValue()}</Badge> },
        { accessorKey: 'size', header: 'Size', cell: ({ getValue }) => fmtSize(getValue()) },
        {
            accessorKey: 'created_at',
            header: 'Uploaded',
            cell: ({ row }) => (
                <div>
                    <div className="text-sm">{formatDateTime(row.original.created_at)}</div>
                    <div className="text-xs text-muted-foreground">{row.original.uploaded_by ?? '—'}</div>
                </div>
            ),
        },
        { accessorKey: 'notes', header: 'Notes', cell: ({ getValue }) => getValue() ?? <span className="text-muted-foreground">—</span> },
        {
            id: 'actions',
            header: 'Actions',
            enableSorting: false,
            cell: ({ row }) => (
                <div className="flex items-center gap-1">
                    <ActionButton label="Open" href={url(`patients/${patient.id}/documents/${row.original.id}`)}>
                        <Download className="h-4 w-4" />
                    </ActionButton>
                    {can('B1.7.void') && (
                        <ActionButton label="Delete" destructive onClick={() => setDeleting(row.original)}>
                            <Trash2 className="h-4 w-4" />
                        </ActionButton>
                    )}
                </div>
            ),
        },
    ];

    return (
        <AppLayout
            title={`Documents — ${patient.name}`}
            description={`${patient.mrn} · ID copies, referral letters, consent forms and the profile photo. Files are stored privately and served through this page only.`}
            breadcrumbs={[
                { label: 'Patients', href: url('patients') },
                { label: patient.mrn, href: url(`patients/${patient.id}`) },
                { label: 'Documents' },
            ]}
        >
            {flash?.success && (
                <div className="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                    {flash.success}
                </div>
            )}

            <div className="grid max-w-5xl grid-cols-1 gap-6 lg:grid-cols-3">
                {/* Photo */}
                <section className="rounded-lg border bg-white p-6 shadow-sm">
                    <h2 className="mb-4 text-sm font-semibold">Profile photo</h2>
                    <div className="mb-4 flex h-36 w-36 items-center justify-center overflow-hidden rounded-lg bg-[#0d4f43]/10">
                        {patient.has_photo ? (
                            <img
                                key={photoKey}
                                src={url(`patients/${patient.id}/photo`)}
                                alt={patient.name}
                                className="h-full w-full object-cover"
                            />
                        ) : (
                            <Camera className="h-10 w-10 text-[#0d4f43]/40" />
                        )}
                    </div>
                    {can('B1.7.edit') ? (
                        <form onSubmit={uploadPhoto} className="space-y-2">
                            <FormField error={photoForm.errors.photo} hint="JPG or PNG, max 5 MB">
                                <Input type="file" accept="image/jpeg,image/png"
                                    onChange={(e) => photoForm.setData('photo', e.target.files?.[0] ?? null)} />
                            </FormField>
                            <Button type="submit" size="sm" disabled={!photoForm.data.photo || photoForm.processing}>
                                <Upload className="h-4 w-4" />
                                {photoForm.processing ? 'Uploading…' : patient.has_photo ? 'Replace photo' : 'Upload photo'}
                            </Button>
                        </form>
                    ) : !patient.has_photo && (
                        <p className="text-xs text-muted-foreground">No photo on file.</p>
                    )}
                </section>

                {/* Upload + list */}
                <section className="rounded-lg border bg-white p-6 shadow-sm lg:col-span-2">
                    {can('B1.7.create') && (
                        <form onSubmit={uploadDoc} className="mb-6 space-y-4 border-b pb-6">
                            <h2 className="text-sm font-semibold">Attach a document</h2>
                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <FormField label="Type" required error={docForm.errors.doc_type}>
                                    <select className={selectClass} value={docForm.data.doc_type}
                                        onChange={(e) => docForm.setData('doc_type', e.target.value)}>
                                        <option value="">—</option>
                                        {docTypes.map((t) => (
                                            <option key={t.id} value={t.id}>{t.name}</option>
                                        ))}
                                    </select>
                                </FormField>
                                <FormField label="Title" required error={docForm.errors.title}>
                                    <Input value={docForm.data.title} placeholder="e.g. National ID front"
                                        onChange={(e) => docForm.setData('title', e.target.value)} />
                                </FormField>
                            </div>
                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <FormField label="File" required error={docForm.errors.file}
                                    hint="PDF, JPG, PNG or DICOM — content is sniffed, not trusted">
                                    <Input type="file" accept=".pdf,.jpg,.jpeg,.png,.dcm"
                                        onChange={(e) => docForm.setData('file', e.target.files?.[0] ?? null)} />
                                </FormField>
                                <FormField label="Notes" error={docForm.errors.notes}>
                                    <Input value={docForm.data.notes}
                                        onChange={(e) => docForm.setData('notes', e.target.value)} />
                                </FormField>
                            </div>
                            <Button type="submit" size="sm" disabled={docForm.processing}>
                                <FileText className="h-4 w-4" />
                                {docForm.processing ? 'Uploading…' : 'Upload document'}
                            </Button>
                        </form>
                    )}

                    <DataTable columns={columns} data={documents}
                        searchPlaceholder="Search documents…"
                        emptyTitle="No documents" emptyDescription="Attach a document above." />
                </section>
            </div>

            <Dialog open={Boolean(deleting)} onOpenChange={(open) => !open && setDeleting(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Delete “{deleting?.title}”?</DialogTitle>
                        <DialogDescription>
                            The document is soft-deleted: the file is retained for audit, but the
                            record leaves the list. Restoring it needs database access.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDeleting(null)}>Cancel</Button>
                        <Button variant="destructive" onClick={destroy}>Delete document</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
