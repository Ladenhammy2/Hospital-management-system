import { useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import {
    ArrowLeft,
    Baby,
    CircleCheck,
    Download,
    FileEdit,
    History,
    Image as ImageIcon,
    Link2,
    Printer,
    Send,
    Signature,
    Syringe,
    Trash2,
    TriangleAlert,
    Undo2,
    Upload,
} from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import {
    Dialog, DialogContent, DialogDescription, DialogFooter,
    DialogHeader, DialogTitle,
} from '@/src/components/ui/dialogs';
import { FormField } from '@/src/components/ui/forms';
import { usePermissions } from '@/src/hooks/use-permissions';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

const REPORT_STATUS = { draft: 'outline', final: 'warning', amended: 'destructive' };

/** B7.3 — the report desk: the radiologist dictates (draft → submit),
 *  the approver signs or bounces (Z-4 — never the dictator's own work
 *  unless the role holds B7.3S), and an approved report amends into a
 *  fresh version (C-5). approved_at is the chart/print gate. */
export default function ReportForm({ item, report, versions, templates }) {
    const { auth } = usePage().props;
    const { can } = usePermissions();


    const me = auth?.user?.id;

    const [form, setForm] = useState({
        technique: report?.technique ?? '',
        findings: report?.findings ?? '',
        impression: report?.impression ?? '',
        notes: report?.notes ?? '',
    });
    const [rejectOpen, setRejectOpen] = useState(false);
    const [rejectReason, setRejectReason] = useState('');
    const [amendOpen, setAmendOpen] = useState(false);
    const [amendReason, setAmendReason] = useState('');
    const [imageFiles, setImageFiles] = useState([]);
    const [uploading, setUploading] = useState(false);
    const [pacsUid, setPacsUid] = useState(item.pacs_study_uid ?? '');
    const [pacsUrl, setPacsUrl] = useState(item.pacs_url ?? '');

    const isDraftEditable = (!report || report.status === 'draft')
        && (!report || report.reported_by === me)
        && can('B7.3.create');
    const canFinalize = report?.status === 'draft' && report.reported_by === me && can('B7.3.edit');
    const canApprove = report?.status === 'final' && !report.approved && can('B7.3.approve')
        && (report.reported_by !== me || can('B7.3S.approve'));
    const blockedOwnApproval = report?.status === 'final' && !report.approved
        && report.reported_by === me && !can('B7.3S.approve');
    const canAmend = report?.approved && can('B7.3.edit');

    const set = (k) => (e) => setForm((f) => ({ ...f, [k]: e.target.value }));
    // A7.4 — apply boilerplate to the fields the template provides.
    const applyTemplate = (id) => {
        const t = (templates ?? []).find((x) => x.id === Number(id));
        if (!t) return;
        setForm((f) => ({
            ...f,
            technique: t.technique ?? f.technique,
            findings: t.findings ?? f.findings,
            impression: t.impression ?? f.impression,
        }));
    };
    const saveDraft = () => router.post(
        url(`radiology/items/${item.id}/report`), form,
        { preserveScroll: true });
    const submitFinal = () => router.post(
        url(`radiology/reports/${report.id}/finalize`), {},
        { preserveScroll: true });
    const approve = () => router.post(
        url(`radiology/reports/${report.id}/approve`), {},
        { preserveScroll: true });
    const reject = () => router.post(
        url(`radiology/reports/${report.id}/reject`), { reason: rejectReason },
        { preserveScroll: true, onSuccess: () => { setRejectOpen(false); setRejectReason(''); } });
    const amend = () => router.post(
        url(`radiology/reports/${report.id}/amend`), { reason: amendReason },
        { preserveScroll: true });
    const uploadImage = () => {
        if (imageFiles.length === 0) return;
        setUploading(true);
        router.post(url(`radiology/reports/${report.id}/images`), { images: imageFiles }, {
            forceFormData: true, preserveScroll: true,
            onFinish: () => { setUploading(false); setImageFiles([]); },
        });
    };
    const removeImage = (id) => router.delete(
        url(`radiology/images/${id}`), { preserveScroll: true });
    const linkPacs = () => router.post(
        url(`radiology/items/${item.id}/pacs-link`),
        { study_uid: pacsUid, pacs_url: pacsUrl || null },
        { preserveScroll: true });

    const textarea = 'w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm';

    return (
        <AppLayout
            title={`Report — ${item.study}${item.side ? ` (${item.side})` : ''}`}
            description={`${item.modality}${item.region ? ` · ${item.region}` : ''} · v${report?.version ?? '—'} ${report?.status ?? 'no draft'}`}
            breadcrumbs={[
                { label: 'Radiology' },
                { label: 'Worklist', href: url('radiology') },
                { label: `Report — ${item.study}` },
            ]}
        >



            {/* C-1 — the identification banner every report carries. */}
            <div className="mb-4 rounded-lg border bg-white p-4 shadow-sm">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <div className="flex items-center gap-2">
                            <span className="text-lg font-semibold">{item.patient?.name ?? '—'}</span>
                            <Badge variant={item.priority === 'stat' ? 'destructive' : item.priority === 'urgent' ? 'warning' : 'outline'}>
                                {item.priority?.toUpperCase()}
                            </Badge>
                            {report && (
                                <Badge variant={REPORT_STATUS[report.status] ?? 'outline'}>
                                    v{report.version} {report.approved ? 'APPROVED' : report.status.toUpperCase()}
                                </Badge>
                            )}
                        </div>
                        <div className="mt-1 text-sm text-muted-foreground">
                            {item.patient?.mrn} · {item.patient?.sex} · {item.patient?.age}
                            {' · '}{item.visit_number} · ordered by {item.ordered_by} {item.ordered_at}
                            {item.indication && ` · for: ${item.indication}`}
                        </div>
                        <div className="mt-1 text-xs text-muted-foreground">
                            Booked {item.scheduled_for ?? '—'} · performed {item.performed_at ?? '—'} by {item.performed_by ?? '—'}
                            {item.perform_note && ` — ${item.perform_note}`}
                        </div>
                        {item.clinical_note && (
                            <div className="mt-1 text-xs italic text-muted-foreground">“{item.clinical_note}”</div>
                        )}
                    </div>
                    <div className="flex gap-2">
                        {report?.approved && can('B7.5.view') && (
                            <Button variant="outline" size="sm" asChild>
                                <a href={url(`radiology/reports/${report.id}/print`)} target="_blank" rel="noreferrer">
                                    <Printer className="h-4 w-4" /> Print v{report.version}
                                </a>
                            </Button>
                        )}
                        <Button variant="outline" size="sm" asChild>
                            <Link href={url('radiology')}><ArrowLeft className="h-4 w-4" /> Worklist</Link>
                        </Button>
                    </div>
                </div>

                {(item.contrast_flag || item.pregnancy_flag || (item.patient?.allergies ?? []).length > 0) && (
                    <div className="mt-3 flex flex-wrap items-center gap-2 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900">
                        <TriangleAlert className="h-4 w-4" />
                        {item.contrast_flag && <Badge variant="warning"><Syringe className="mr-1 h-3 w-3" />Contrast allergy flag</Badge>}
                        {item.pregnancy_flag && <Badge variant="destructive"><Baby className="mr-1 h-3 w-3" />Pregnancy flag — ionizing study</Badge>}
                        {(item.patient?.allergies ?? []).length > 0 && (
                            <span className="text-xs">Drug allergies: {item.patient.allergies.join(', ')}</span>
                        )}
                    </div>
                )}
            </div>

            {report?.rejected_reason && report.status === 'draft' && (
                <div className="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                    <Undo2 className="mr-1 inline h-4 w-4" />
                    Rejected by the approver — {report.rejected_reason}
                </div>
            )}

            <div className="grid grid-cols-1 gap-6 lg:grid-cols-4">
                <div className="space-y-6 lg:col-span-3">
                    {/* Dictation — editable while it's my draft. */}
                    <Section title="Report body" actions={report && (
                        <span className="text-xs text-muted-foreground">
                            dictated by {report.reported_by_name} {report.reported_at}
                        </span>
                    )}>
                        {isDraftEditable ? (
                            <div className="space-y-4">
                                {(templates ?? []).length > 0 && (
                                    <div className="flex items-center gap-2 rounded-md border border-teal-100 bg-teal-50/40 px-3 py-2">
                                        <span className="text-xs font-medium text-teal-800">Template</span>
                                        <SearchableSelect value="" onChange={(v) => v && applyTemplate(v)}
                                            placeholder="Start from boilerplate…"
                                            options={templates.map((t) => ({ value: t.id, label: t.name }))}
                                            className="h-8 w-56 text-xs" />
                                        <span className="text-[10px] text-muted-foreground">
                                            fills the sections below — edit freely after
                                        </span>
                                    </div>
                                )}
                                <FormField label="Technique" hint="Views, contrast, dose — what was done">
                                    <textarea rows={2} value={form.technique} onChange={set('technique')} className={textarea} />
                                </FormField>
                                <FormField label="Findings" hint="What the study shows">
                                    <textarea rows={8} value={form.findings} onChange={set('findings')} className={textarea} />
                                </FormField>
                                <FormField label="Impression" required hint="The conclusion — required to submit">
                                    <textarea rows={3} value={form.impression} onChange={set('impression')} className={textarea} />
                                </FormField>
                                <FormField label="Internal note" hint="Desk note — not part of the printed report">
                                    <input value={form.notes} onChange={set('notes')} maxLength={500}
                                        className="h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm" />
                                </FormField>
                                <div className="flex justify-end gap-2">
                                    <Button variant="outline" onClick={saveDraft}>
                                        <FileEdit className="h-4 w-4" /> Save draft
                                    </Button>
                                    {canFinalize && (
                                        <Button onClick={submitFinal} disabled={!form.impression.trim()}>
                                            <Send className="h-4 w-4" /> Submit for approval
                                        </Button>
                                    )}
                                </div>
                            </div>
                        ) : report ? (
                            <div className="space-y-4 text-sm">
                                {report.technique && (
                                    <div>
                                        <div className="mb-1 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Technique</div>
                                        <p className="whitespace-pre-wrap">{report.technique}</p>
                                    </div>
                                )}
                                {report.findings && (
                                    <div>
                                        <div className="mb-1 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Findings</div>
                                        <p className="whitespace-pre-wrap">{report.findings}</p>
                                    </div>
                                )}
                                <div>
                                    <div className="mb-1 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Impression</div>
                                    <p className="whitespace-pre-wrap font-medium">{report.impression ?? '—'}</p>
                                </div>
                                {report.approved && (
                                    <div className="rounded border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs text-emerald-800">
                                        <CircleCheck className="mr-1 inline h-3.5 w-3.5" />
                                        Approved by {report.approved_by} {report.approved_at}
                                    </div>
                                )}
                            </div>
                        ) : (
                            <p className="text-sm text-muted-foreground">
                                No dictation yet — the dictating radiologist opens the draft from here.
                            </p>
                        )}

                        {/* Approval lane */}
                        {(canApprove || blockedOwnApproval || (report?.status === 'final' && !report.approved && can('B7.3.approve'))) && report && (
                            <div className="mt-5 flex flex-wrap items-center justify-end gap-2 border-t pt-4">
                                {blockedOwnApproval ? (
                                    <span className="text-xs text-muted-foreground">
                                        <Signature className="mr-1 inline h-3.5 w-3.5" />
                                        Your report awaits a second signature (Z-4 SoD).
                                    </span>
                                ) : canApprove ? (
                                    <>
                                        <Button variant="outline" onClick={() => { setRejectReason(''); setRejectOpen(true); }}>
                                            Reject to dictation
                                        </Button>
                                        <Button onClick={approve}>
                                            <Signature className="h-4 w-4" /> Approve report
                                        </Button>
                                    </>
                                ) : null}
                            </div>
                        )}

                        {/* Amend lane — C-5 */}
                        {canAmend && (
                            <div className="mt-5 flex items-center justify-between gap-2 border-t pt-4">
                                <span className="text-xs text-muted-foreground">
                                    Approved reports are immutable — a correction opens a new version (C-5).
                                </span>
                                <Button variant="outline" onClick={() => { setAmendReason(''); setAmendOpen(true); }}>
                                    <History className="h-4 w-4" /> Amend → v{(report?.version ?? 0) + 1}
                                </Button>
                            </div>
                        )}
                    </Section>
                </div>

                {/* C-5 — the version rail. */}
                <div className="space-y-6">
                    <Section title="Versions" icon={History}>
                        {versions.length === 0 ? (
                            <p className="text-xs text-muted-foreground">No versions yet.</p>
                        ) : (
                            <div className="space-y-2">
                                {versions.map((v) => (
                                    <div key={v.id} className={cn('rounded border px-3 py-2 text-xs',
                                        v.id === report?.id ? 'border-teal-300 bg-teal-50/50' : '')}>
                                        <div className="flex items-center justify-between">
                                            <span className="font-medium">v{v.version}</span>
                                            <Badge variant={REPORT_STATUS[v.status] ?? 'outline'} className="px-1 text-[9px]">
                                                {v.status.toUpperCase()}
                                            </Badge>
                                        </div>
                                        <div className="mt-0.5 text-muted-foreground">
                                            {v.reported_by} · {v.reported_at}
                                        </div>
                                        {v.amendment_reason && (
                                            <div className="mt-0.5 italic text-muted-foreground">
                                                amends: “{v.amendment_reason}”
                                            </div>
                                        )}
                                        {v.approved_at && can('B7.5.view') && (
                                            <a href={url(`radiology/reports/${v.id}/print`)} target="_blank" rel="noreferrer"
                                                className="mt-1 inline-flex items-center gap-1 text-teal-700 hover:underline">
                                                <Printer className="h-3 w-3" /> print
                                            </a>
                                        )}
                                    </div>
                                ))}
                            </div>
                        )}
                    </Section>

                    {/* B7.4 — attached images (strict allow-list, private disk). */}
                    {report && (
                        <Section title="Images" icon={ImageIcon}>
                            {(report.images ?? []).length === 0 ? (
                                <p className="text-xs text-muted-foreground">
                                    No images attached. Attachments are metadata on this version —
                                    a new version re-attaches its own.
                                </p>
                            ) : (
                                <div className="space-y-2">
                                    {report.images.map((im) => (
                                        <div key={im.id} className="flex items-center justify-between gap-2 rounded border px-3 py-2 text-xs">
                                            <div className="min-w-0">
                                                <div className="truncate font-medium">{im.name}</div>
                                                <div className="text-muted-foreground">
                                                    {im.size_kb ? `${im.size_kb} KB · ` : ''}{im.uploaded_by} · {im.uploaded_at}
                                                </div>
                                            </div>
                                            <div className="flex shrink-0 gap-1">
                                                {can('B7.4.view') && (
                                                    <a href={url(`radiology/images/${im.id}`)} target="_blank" rel="noreferrer"
                                                        className="text-muted-foreground hover:text-teal-700" title="Open">
                                                        <Download className="h-3.5 w-3.5" />
                                                    </a>
                                                )}
                                                {can('B7.4.edit') && (
                                                    <button type="button" onClick={() => removeImage(im.id)}
                                                        className="text-muted-foreground hover:text-red-600" title="Detach">
                                                        <Trash2 className="h-3.5 w-3.5" />
                                                    </button>
                                                )}
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}
                            {can('B7.4.create') && (
                                <div className="mt-3 space-y-2 border-t pt-3">
                                    <div className="flex items-center gap-2">
                                        <input type="file" multiple accept=".jpg,.jpeg,.png,.webp,.dcm,.pdf"
                                            onChange={(e) => setImageFiles(Array.from(e.target.files ?? []))}
                                            className="w-full text-xs file:mr-2 file:rounded file:border-0 file:bg-teal-50 file:px-2 file:py-1 file:text-xs file:text-teal-700" />
                                        <Button size="sm" variant="outline" disabled={imageFiles.length === 0 || uploading} onClick={uploadImage}>
                                            <Upload className="h-3.5 w-3.5" />
                                            Attach{imageFiles.length > 1 ? ` (${imageFiles.length})` : ''}
                                        </Button>
                                    </div>
                                    {imageFiles.length > 1 && (
                                        <ul className="space-y-0.5 text-[11px] text-muted-foreground">
                                            {imageFiles.map((f, k) => <li key={k} className="truncate">· {f.name}</li>)}
                                        </ul>
                                    )}
                                </div>
                            )}
                        </Section>
                    )}

                    {/* Phase-2 — the PACS study link (pushed by a `pacs`-scope
                        integration key, or linked by hand here). */}
                    <Section title="PACS study" icon={Link2}>
                        {item.pacs_study_uid ? (
                            <div className="space-y-1 text-xs">
                                <div className="break-all font-mono">{item.pacs_study_uid}</div>
                                {item.pacs_url && (
                                    <a href={item.pacs_url} target="_blank" rel="noreferrer"
                                        className="inline-flex items-center gap-1 text-teal-700 hover:underline">
                                        Open in viewer <Download className="h-3 w-3" />
                                    </a>
                                )}
                            </div>
                        ) : (
                            <p className="text-xs text-muted-foreground">
                                No PACS study linked — a `pacs`-scope integration can push one,
                                or link it manually.
                            </p>
                        )}
                        {can('B7.4.edit') && (
                            <div className="mt-3 space-y-2 border-t pt-3">
                                <input value={pacsUid} onChange={(e) => setPacsUid(e.target.value)}
                                    placeholder="Study Instance UID" maxLength={128}
                                    className="h-9 w-full rounded-md border border-input bg-white px-3 font-mono text-xs shadow-sm" />
                                <input value={pacsUrl} onChange={(e) => setPacsUrl(e.target.value)}
                                    placeholder="Viewer URL (optional)" maxLength={500}
                                    className="h-9 w-full rounded-md border border-input bg-white px-3 text-xs shadow-sm" />
                                <Button size="sm" variant="outline" disabled={pacsUid.trim() === ''} onClick={linkPacs}>
                                    <Link2 className="h-3.5 w-3.5" /> {item.pacs_study_uid ? 'Relink' : 'Link'}
                                </Button>
                            </div>
                        )}
                    </Section>
                </div>
            </div>

            {/* Reject dialog */}
            <Dialog open={rejectOpen} onOpenChange={(v) => !v && setRejectOpen(false)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Reject report v{report?.version}</DialogTitle>
                        <DialogDescription>
                            Bounces the report back to the dictator's draft — your reason is
                            required and reaches their desk.
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Rejection reason" required>
                        <input value={rejectReason} onChange={(e) => setRejectReason(e.target.value)}
                            maxLength={300}
                            className="h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm" />
                    </FormField>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setRejectOpen(false)}>Cancel</Button>
                        <Button variant="destructive" disabled={rejectReason.trim().length < 3} onClick={reject}>
                            Reject report
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Amend dialog — C-5 */}
            <Dialog open={amendOpen} onOpenChange={(v) => !v && setAmendOpen(false)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Amend report v{report?.version}</DialogTitle>
                        <DialogDescription>
                            The approved version stays frozen as history; a new draft carries your
                            reason and re-enters the approval chain (C-5).
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Amendment reason" required>
                        <input value={amendReason} onChange={(e) => setAmendReason(e.target.value)}
                            maxLength={300}
                            className="h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm" />
                    </FormField>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setAmendOpen(false)}>Cancel</Button>
                        <Button disabled={amendReason.trim().length < 3} onClick={amend}>
                            Open v{(report?.version ?? 0) + 1}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
