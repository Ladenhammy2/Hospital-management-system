import { useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import {
    ArrowLeft,
    CircleCheck,
    Download,
    FileEdit,
    History,
    PackagePlus,
    Paperclip,
    Printer,
    Send,
    Signature,
    Trash2,
    TriangleAlert,
    Undo2,
    Upload,
} from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import {
    Dialog, DialogContent, DialogDescription, DialogFooter,
    DialogHeader, DialogTitle,
} from '@/src/components/ui/dialogs';
import { FormField } from '@/src/components/ui/forms';
import { Input } from '@/src/components/ui/inputs';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { usePermissions } from '@/src/hooks/use-permissions';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

const REPORT_STATUS = { draft: 'outline', final: 'warning', amended: 'destructive' };

// Section labels per document kind — the same body schema carries
// the op note and the anaesthesia chart.
const DOC_LABEL = {
    op_note: {
        title: 'Operative note',
        technique: 'Technique',
        techniqueHint: 'Anaesthesia, positioning, prep — what was done, step by step',
        findings: 'Findings',
        findingsHint: 'What the procedure showed',
        outcome: 'Assessment & plan',
        outcomeHint: 'The conclusion + disposition — required to submit',
        complications: 'Complications',
        complicationsHint: 'EBL, adverse events — or "none"',
    },
    anaesthesia: {
        title: 'Anaesthesia chart',
        technique: 'Agents & technique',
        techniqueHint: 'Drugs, doses, airway, monitoring',
        findings: 'Course',
        findingsHint: 'Vitals and events through the case',
        outcome: 'Recovery status',
        outcomeHint: 'Emergence + disposition — required to submit',
        complications: 'Anaesthetic events',
        complicationsHint: 'Hypotension, reactions — or "none"',
    },
};
const DOC_NAME = { op_note: 'Op note', anaesthesia: 'Anaesthesia chart' };

/** B4.8 — the record desk: the clinician dictates the operative note
 *  (and the anaesthesia chart when the line ran under deep
 *  anaesthesia), submits it, the approver signs or bounces
 *  (Z-4 — never the dictator's own work unless B4.8S), and an
 *  approved record amends into a fresh version (C-5). approved_at is
 *  the chart/print gate; the item only reaches `approved` when every
 *  required document is signed. */
export default function RecordForm({ item, op_note, anaesthesia, required_docs, versions, materials = [], kit = [], consumableOptions = [], consent_docs = [] }) {
    const { auth } = usePage().props;
    const { can } = usePermissions();
    const me = auth?.user?.id;

    const docs = {
        op_note: op_note,
        ...(item.anesthesia ? { anaesthesia } : {}),
    };
    const [doc, setDoc] = useState('op_note');
    const record = docs[doc];

    const [form, setForm] = useState({
        technique: record?.technique ?? '',
        findings: record?.findings ?? '',
        outcome: record?.outcome ?? '',
        complications: record?.complications ?? '',
        notes: record?.notes ?? '',
    });
    const [rejectOpen, setRejectOpen] = useState(false);
    const [rejectReason, setRejectReason] = useState('');
    const [amendOpen, setAmendOpen] = useState(false);
    const [amendReason, setAmendReason] = useState('');
    // B4.10 — materials correction (editable while item is `done`;
    // frozen from `documented` — the service posts deltas).
    const materialsEditable = item.status === 'done' && can('B4.10.edit');
    const [matRows, setMatRows] = useState(() =>
        (materials.length > 0 ? materials : (kit ?? []).map((k) => ({
            drug_id: k.drug_id, drug: k.drug, qty_used: '0',
        })))
            .map((m) => ({ drug_id: m.drug_id, drug: m.drug, qty_used: String(m.qty_used) })));
    const setMatRow = (i, patch) => setMatRows((ms) => ms.map((m, j) => (j === i ? { ...m, ...patch } : m)));
    const addMatRow = () => setMatRows((ms) => [...ms, { drug_id: '', drug: '', qty_used: '1' }]);
    const removeMatRow = (i) => setMatRows((ms) => ms.filter((_, j) => j !== i));
    const saveMaterials = () => router.post(
        url(`procedure-room/items/${item.id}/materials`),
        {
            materials: matRows
                .filter((m) => m.drug_id)
                .map((m) => ({ drug_id: m.drug_id, qty_used: Number(m.qty_used) || 0 })),
        },
        { preserveScroll: true });
    // B4.11 — consent-document attachments (allow-list, private disk).
    const [docFiles, setDocFiles] = useState([]);
    const [docUploading, setDocUploading] = useState(false);
    const uploadDocs = () => {
        if (docFiles.length === 0) return;
        setDocUploading(true);
        router.post(url(`procedure-room/items/${item.id}/consent-docs`), { documents: docFiles }, {
            forceFormData: true, preserveScroll: true,
            onFinish: () => { setDocUploading(false); setDocFiles([]); },
        });
    };
    const removeDoc = (id) => router.delete(
        url(`procedure-room/consent-docs/${id}`), { preserveScroll: true });

    const switchDoc = (d) => {
        setDoc(d);
        const r = docs[d];
        setForm({
            technique: r?.technique ?? '',
            findings: r?.findings ?? '',
            outcome: r?.outcome ?? '',
            complications: r?.complications ?? '',
            notes: r?.notes ?? '',
        });
    };

    const isDraftEditable = (!record || record.status === 'draft')
        && (!record || record.reported_by === me)
        && can('B4.8.create');
    const canFinalize = record?.status === 'draft' && record.reported_by === me && can('B4.8.edit');
    const canApprove = record?.status === 'final' && !record.approved && can('B4.8.approve')
        && (record.reported_by !== me || can('B4.8S.approve'));
    const blockedOwnApproval = record?.status === 'final' && !record.approved
        && record.reported_by === me && !can('B4.8S.approve');
    const canAmend = record?.approved && can('B4.8.edit');

    const set = (k) => (e) => setForm((f) => ({ ...f, [k]: e.target.value }));
    const saveDraft = () => router.post(
        url(`procedure-room/items/${item.id}/record`), { ...form, doc_type: doc },
        { preserveScroll: true });
    const submitFinal = () => router.post(
        url(`procedure-room/records/${record.id}/finalize`), {},
        { preserveScroll: true });
    const approve = () => router.post(
        url(`procedure-room/records/${record.id}/approve`), {},
        { preserveScroll: true });
    const reject = () => router.post(
        url(`procedure-room/records/${record.id}/reject`), { reason: rejectReason },
        { preserveScroll: true, onSuccess: () => { setRejectOpen(false); setRejectReason(''); } });
    const amend = () => router.post(
        url(`procedure-room/records/${record.id}/amend`), { reason: amendReason },
        { preserveScroll: true });

    const textarea = 'w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm';
    const L = DOC_LABEL[doc];
    const pendingDocs = required_docs.filter(
        (d) => !(docs[d] && docs[d].approved));

    return (
        <AppLayout
            title={`Record — ${item.procedure}${item.site ? ` (${item.site})` : ''}`}
            description={`${item.category ?? ''}${item.anesthesia ? ` · ${item.anesthesia} anaesthesia` : ''} · item ${item.status}`}
            breadcrumbs={[
                { label: 'Procedures' },
                { label: 'Room worklist', href: url('procedure-room') },
                { label: `Record — ${item.procedure}` },
            ]}
        >
            {/* C-1 — the identification banner every record carries. */}
            <div className="mb-4 rounded-lg border bg-white p-4 shadow-sm">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <div className="flex items-center gap-2">
                            <span className="text-lg font-semibold">{item.patient?.name ?? '—'}</span>
                            {item.patient?.walkin && (
                                <Badge variant="secondary" className="px-1.5 text-[10px]">WALK-IN</Badge>
                            )}
                            <Badge variant={item.priority === 'stat' ? 'destructive' : item.priority === 'urgent' ? 'warning' : 'outline'}>
                                {item.priority?.toUpperCase()}
                            </Badge>
                            <Badge variant={item.status === 'approved' ? 'success' : item.status === 'documented' ? 'warning' : 'outline'}>
                                {item.status.toUpperCase()}
                            </Badge>
                        </div>
                        <div className="mt-1 text-sm text-muted-foreground">
                            {item.patient?.mrn ?? 'unregistered'} · {item.patient?.sex} · {item.patient?.age}
                            {' · '}{item.visit_number} · ordered by {item.ordered_by} {item.ordered_at}
                            {item.indication && ` · for: ${item.indication}`}
                        </div>
                        <div className="mt-1 text-xs text-muted-foreground">
                            {item.room ? `Room ${item.room} · ` : ''}performed {item.performed_at ?? '—'} by {item.performed_by ?? '—'}
                            {item.perform_note && ` — ${item.perform_note}`}
                        </div>
                        {item.clinical_note && (
                            <div className="mt-1 text-xs italic text-muted-foreground">“{item.clinical_note}”</div>
                        )}
                    </div>
                    <div className="flex gap-2">
                        {can('B4.9.view') && (
                            <Button variant="outline" size="sm" asChild>
                                <a href={url(`procedure-room/items/${item.id}/sheet`)} target="_blank" rel="noreferrer">
                                    <Printer className="h-4 w-4" /> Sheet
                                </a>
                            </Button>
                        )}
                        <Button variant="outline" size="sm" asChild>
                            <Link href={url('procedure-room')}><ArrowLeft className="h-4 w-4" /> Worklist</Link>
                        </Button>
                    </div>
                </div>

                {(item.consent_obtained || item.consent_required || pendingDocs.length > 0) && (
                    <div className="mt-3 flex flex-wrap items-center gap-2 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900">
                        <TriangleAlert className="h-4 w-4" />
                        {item.consent_obtained && (
                            <Badge variant="success" className="text-[10px]">
                                consent ✓{item.consent_note ? ` — ${item.consent_note}` : ''}
                            </Badge>
                        )}
                        {item.consent_required && !item.consent_obtained && (
                            <Badge variant="warning" className="text-[10px]">consent required — not on file</Badge>
                        )}
                        {pendingDocs.length > 0 && (
                            <span className="text-xs">
                                Item stays <b>documented</b> until signed: {pendingDocs.map((d) => DOC_NAME[d]).join(' + ')} pending
                            </span>
                        )}
                    </div>
                )}
            </div>

            {/* Document tabs — op note always; anaesthesia chart when
                the line carries an anaesthesia class. */}
            <div className="mb-4 inline-flex rounded-md border bg-muted/40 p-0.5">
                {Object.keys(docs).map((d) => (
                    <button key={d} type="button" onClick={() => switchDoc(d)}
                        className={cn('rounded px-3 py-1.5 text-sm transition-colors',
                            doc === d ? 'bg-[#0d6b58] text-white' : 'text-muted-foreground hover:text-foreground')}>
                        {DOC_NAME[d]}
                        {docs[d]?.approved ? ' ✓' : docs[d] ? ` · v${docs[d].version} ${docs[d].status}` : ''}
                        {required_docs.includes(d) && !docs[d]?.approved && ' *'}
                    </button>
                ))}
            </div>

            {record?.rejected_reason && record.status === 'draft' && (
                <div className="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                    <Undo2 className="mr-1 inline h-4 w-4" />
                    Rejected by the approver — {record.rejected_reason}
                </div>
            )}

            <div className="grid grid-cols-1 gap-6 lg:grid-cols-4">
                <div className="space-y-6 lg:col-span-3">
                    <Section title={L.title} actions={record && (
                        <span className="text-xs text-muted-foreground">
                            v{record.version} {record.status} · dictated by {record.reported_by_name} {record.reported_at}
                        </span>
                    )}>
                        {isDraftEditable ? (
                            <div className="space-y-4">
                                <FormField label={L.technique} hint={L.techniqueHint}>
                                    <textarea rows={3} value={form.technique} onChange={set('technique')} className={textarea} />
                                </FormField>
                                <FormField label={L.findings} hint={L.findingsHint}>
                                    <textarea rows={6} value={form.findings} onChange={set('findings')} className={textarea} />
                                </FormField>
                                <FormField label={L.outcome} required hint={L.outcomeHint}>
                                    <textarea rows={3} value={form.outcome} onChange={set('outcome')} className={textarea} />
                                </FormField>
                                <FormField label={L.complications} hint={L.complicationsHint}>
                                    <textarea rows={2} value={form.complications} onChange={set('complications')} className={textarea} />
                                </FormField>
                                <FormField label="Internal note" hint="Desk note — not part of the printed record">
                                    <input value={form.notes} onChange={set('notes')} maxLength={500}
                                        className="h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm" />
                                </FormField>
                                <div className="flex justify-end gap-2">
                                    <Button variant="outline" onClick={saveDraft}>
                                        <FileEdit className="h-4 w-4" /> Save draft
                                    </Button>
                                    {canFinalize && (
                                        <Button onClick={submitFinal} disabled={!form.outcome.trim()}>
                                            <Send className="h-4 w-4" /> Submit for approval
                                        </Button>
                                    )}
                                </div>
                            </div>
                        ) : record ? (
                            <div className="space-y-4 text-sm">
                                {record.technique && (
                                    <div>
                                        <div className="mb-1 text-xs font-semibold uppercase tracking-wide text-muted-foreground">{L.technique}</div>
                                        <p className="whitespace-pre-wrap">{record.technique}</p>
                                    </div>
                                )}
                                {record.findings && (
                                    <div>
                                        <div className="mb-1 text-xs font-semibold uppercase tracking-wide text-muted-foreground">{L.findings}</div>
                                        <p className="whitespace-pre-wrap">{record.findings}</p>
                                    </div>
                                )}
                                <div>
                                    <div className="mb-1 text-xs font-semibold uppercase tracking-wide text-muted-foreground">{L.outcome}</div>
                                    <p className="whitespace-pre-wrap font-medium">{record.outcome ?? '—'}</p>
                                </div>
                                {record.complications && (
                                    <div>
                                        <div className="mb-1 text-xs font-semibold uppercase tracking-wide text-muted-foreground">{L.complications}</div>
                                        <p className="whitespace-pre-wrap">{record.complications}</p>
                                    </div>
                                )}
                                {record.approved && (
                                    <div className="rounded border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs text-emerald-800">
                                        <CircleCheck className="mr-1 inline h-3.5 w-3.5" />
                                        Approved by {record.approved_by} {record.approved_at}
                                    </div>
                                )}
                            </div>
                        ) : (
                            <p className="text-sm text-muted-foreground">
                                No {L.title.toLowerCase()} yet — the clinician opens the draft from here.
                            </p>
                        )}

                        {/* Approval lane */}
                        {(canApprove || blockedOwnApproval || (record?.status === 'final' && !record.approved && can('B4.8.approve'))) && record && (
                            <div className="mt-5 flex flex-wrap items-center justify-end gap-2 border-t pt-4">
                                {blockedOwnApproval ? (
                                    <span className="text-xs text-muted-foreground">
                                        <Signature className="mr-1 inline h-3.5 w-3.5" />
                                        Your record awaits a second signature (Z-4 SoD).
                                    </span>
                                ) : canApprove ? (
                                    <>
                                        <Button variant="outline" onClick={() => { setRejectReason(''); setRejectOpen(true); }}>
                                            Reject to dictation
                                        </Button>
                                        <Button onClick={approve}>
                                            <Signature className="h-4 w-4" /> Approve {DOC_NAME[doc].toLowerCase()}
                                        </Button>
                                    </>
                                ) : null}
                            </div>
                        )}

                        {/* Print + Amend lane — C-5 */}
                        {(record?.approved || canAmend) && record && (
                            <div className="mt-5 flex items-center justify-between gap-2 border-t pt-4">
                                <span className="text-xs text-muted-foreground">
                                    Approved records are immutable — a correction opens a new version (C-5).
                                </span>
                                <div className="flex gap-2">
                                    {record.approved && can('B4.9.view') && (
                                        <Button variant="outline" asChild>
                                            <a href={url(`procedure-room/records/${record.id}/print`)} target="_blank" rel="noreferrer">
                                                <Printer className="h-4 w-4" /> Print v{record.version}
                                            </a>
                                        </Button>
                                    )}
                                    {canAmend && (
                                        <Button variant="outline" onClick={() => { setAmendReason(''); setAmendOpen(true); }}>
                                            <History className="h-4 w-4" /> Amend → v{(record?.version ?? 0) + 1}
                                        </Button>
                                    )}
                                </div>
                            </div>
                        )}
                    </Section>
                </div>

                {/* C-5 — the version rail. */}
                <div className="space-y-6">
                    <Section title="Versions" icon={History}>
                        {versions.length === 0 ? (
                            <p className="text-xs text-muted-foreground">No documents yet.</p>
                        ) : (
                            <div className="space-y-2">
                                {versions.map((v) => (
                                    <div key={v.id} className={cn('rounded border px-3 py-2 text-xs',
                                        v.id === record?.id ? 'border-teal-300 bg-teal-50/50' : '')}>
                                        <div className="flex items-center justify-between">
                                            <span className="font-medium">
                                                {DOC_NAME[v.doc_type]} v{v.version}
                                            </span>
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
                                        {v.approved_at && can('B4.9.view') && (
                                            <a href={url(`procedure-room/records/${v.id}/print`)} target="_blank" rel="noreferrer"
                                                className="mt-1 inline-flex items-center gap-1 text-teal-700 hover:underline">
                                                <Printer className="h-3 w-3" /> print
                                            </a>
                                        )}
                                    </div>
                                ))}
                            </div>
                        )}
                    </Section>

                    {/* B4.11 — scanned consent forms: attach, open,
                        detach (soft delete — binary retained). */}
                    {(item.consent_required || consent_docs.length > 0 || can('B4.11.create')) && (
                        <Section title="Consent documents" icon={Paperclip}>
                            {consent_docs.length === 0 ? (
                                <p className="text-xs text-muted-foreground">
                                    No scanned form attached — the flag + note above is the attestation;
                                    a scan is supporting evidence.
                                </p>
                            ) : (
                                <div className="space-y-2">
                                    {consent_docs.map((d) => (
                                        <div key={d.id} className="flex items-center justify-between gap-2 rounded border px-2.5 py-1.5 text-xs">
                                            <div className="min-w-0">
                                                <div className="truncate font-medium">{d.name}</div>
                                                <div className="text-muted-foreground">
                                                    {d.size_kb} KB · {d.uploaded_by} · {d.uploaded_at}
                                                </div>
                                            </div>
                                            <div className="flex shrink-0 gap-1">
                                                {can('B4.11.view') && (
                                                    <a href={url(`procedure-room/consent-docs/${d.id}`)} target="_blank" rel="noreferrer"
                                                        className="text-muted-foreground hover:text-teal-700" title="Open">
                                                        <Download className="h-3.5 w-3.5" />
                                                    </a>
                                                )}
                                                {can('B4.11.edit') && (
                                                    <button type="button" onClick={() => removeDoc(d.id)}
                                                        className="text-muted-foreground hover:text-red-600" title="Detach">
                                                        <Trash2 className="h-3.5 w-3.5" />
                                                    </button>
                                                )}
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}
                            {can('B4.11.create') && (
                                <div className="mt-3 space-y-2 border-t pt-3">
                                    <div className="flex items-center gap-2">
                                        <input type="file" multiple accept=".jpg,.jpeg,.png,.webp,.pdf"
                                            onChange={(e) => setDocFiles(Array.from(e.target.files ?? []))}
                                            className="w-full text-xs file:mr-2 file:rounded file:border-0 file:bg-teal-50 file:px-2 file:py-1 file:text-xs file:text-teal-700" />
                                        <Button size="sm" variant="outline" disabled={docFiles.length === 0 || docUploading} onClick={uploadDocs}>
                                            <Upload className="h-3.5 w-3.5" />
                                            Attach{docFiles.length > 1 ? ` (${docFiles.length})` : ''}
                                        </Button>
                                    </div>
                                    {docFiles.length > 1 && (
                                        <ul className="space-y-0.5 text-[11px] text-muted-foreground">
                                            {docFiles.map((f, k) => <li key={k} className="truncate">· {f.name}</li>)}
                                        </ul>
                                    )}
                                </div>
                            )}
                        </Section>
                    )}

                    {/* B4.10 — the usage receipt: editable while the
                        item is `done`, frozen once documentation
                        starts. Deltas post to the stock ledger. */}
                    {(matRows.length > 0 || materialsEditable) && (
                        <Section title="Materials used" icon={PackagePlus}>
                            <div className="space-y-2">
                                {matRows.length === 0 && (
                                    <p className="text-xs text-muted-foreground">No consumables recorded.</p>
                                )}
                                {matRows.map((m, i) => (
                                    <div key={i} className="flex items-center gap-2 text-xs">
                                        {materialsEditable && !m.drug ? (
                                            <SearchableSelect
                                                className="h-7 flex-1 text-xs"
                                                value=""
                                                onChange={(v) => {
                                                    const o = consumableOptions.find((x) => String(x.value) === String(v));
                                                    setMatRow(i, { drug_id: o?.value ?? '', drug: o?.label ?? '' });
                                                }}
                                                placeholder="Pick consumable…"
                                                options={consumableOptions}
                                            />
                                        ) : (
                                            <span className="flex-1 font-medium">{m.drug}</span>
                                        )}
                                        {materialsEditable ? (
                                            <input
                                                type="number" min="0" step="any"
                                                value={m.qty_used}
                                                onChange={(e) => setMatRow(i, { qty_used: e.target.value })}
                                                className="h-7 w-16 rounded-md border border-input bg-white px-1.5 text-right text-xs shadow-sm"
                                            />
                                        ) : (
                                            <span className="w-16 text-right tabular-nums">{m.qty_used}</span>
                                        )}
                                        {materialsEditable && (
                                            <button type="button" onClick={() => removeMatRow(i)}
                                                className="text-muted-foreground hover:text-red-600">
                                                <Trash2 className="h-3 w-3" />
                                            </button>
                                        )}
                                    </div>
                                ))}
                                {(materials ?? []).some((m) => m.stock_short) && (
                                    <p className="flex items-center gap-1 text-[10px] text-amber-700">
                                        <TriangleAlert className="h-3 w-3" /> Stock short on a line — the store reconciles.
                                    </p>
                                )}
                                {materialsEditable && (
                                    <div className="flex items-center justify-between border-t pt-2">
                                        {consumableOptions.length > 0 && (
                                            <button type="button" onClick={addMatRow}
                                                className="text-xs text-teal-700 hover:underline">+ Add line</button>
                                        )}
                                        <Button size="sm" variant="outline" className="h-7 text-xs" onClick={saveMaterials}>
                                            Save materials
                                        </Button>
                                    </div>
                                )}
                            </div>
                        </Section>
                    )}
                </div>
            </div>

            {/* Reject dialog */}
            <Dialog open={rejectOpen} onOpenChange={setRejectOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Reject {DOC_NAME[doc].toLowerCase()} v{record?.version}</DialogTitle>
                        <DialogDescription>Back to the dictator's desk — a reason is mandatory.</DialogDescription>
                    </DialogHeader>
                    <FormField label="Reason" required>
                        <Input value={rejectReason} onChange={(e) => setRejectReason(e.target.value)} maxLength={300} />
                    </FormField>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setRejectOpen(false)}>Keep</Button>
                        <Button variant="destructive" onClick={reject} disabled={rejectReason.trim().length < 3}>Reject</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Amend dialog */}
            <Dialog open={amendOpen} onOpenChange={setAmendOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Amend {DOC_NAME[doc].toLowerCase()} v{record?.version}</DialogTitle>
                        <DialogDescription>
                            The approved version is preserved as <i>amended</i> — a fresh draft v{(record?.version ?? 0) + 1}
                            carries your correction through submit + approval again (C-5).
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Amendment reason" required>
                        <Input value={amendReason} onChange={(e) => setAmendReason(e.target.value)} maxLength={300} />
                    </FormField>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setAmendOpen(false)}>Cancel</Button>
                        <Button onClick={amend} disabled={amendReason.trim().length < 3}>Open amendment</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
