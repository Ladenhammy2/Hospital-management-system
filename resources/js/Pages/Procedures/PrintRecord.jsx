import { usePage } from '@inertiajs/react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { PrintableArea } from '@/src/components/printing/printable-area';
import { PrintButton } from '@/src/components/printing/print-button';
import { Button } from '@/src/components/ui/buttons';
import { formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const DOC_TITLE = { op_note: 'Operative Note', anaesthesia: 'Anaesthesia Record' };
const DOC_LABEL = {
    op_note: {
        technique: 'Technique',
        findings: 'Operative findings',
        outcome: 'Assessment & plan',
        complications: 'Complications',
        signer: 'Operating clinician',
    },
    anaesthesia: {
        technique: 'Agents & technique',
        findings: 'Course',
        outcome: 'Recovery status',
        complications: 'Anaesthetic events',
        signer: 'Anaesthetist',
    },
};

/** B4.9 — the printable operative document: C-1 patient block (or the
 *  walk-in buyer), the procedure + all C-9 stamps (ordering clinician,
 *  performer/room, dictating + approving clinician), and the C-5
 *  banners when the version amends or has been superseded. */
export default function PrintRecord({ record, procedure, order, patient }) {
    const { tenant } = usePage().props;
    const L = DOC_LABEL[record.doc_type] ?? DOC_LABEL.op_note;

    return (
        <AppLayout
            title={`${DOC_TITLE[record.doc_type] ?? 'Record'} — ${procedure?.name ?? 'procedure'}`}
            description="Printable operative record"
        >
            <div className="max-w-3xl">
                <p className="mb-4 text-sm text-muted-foreground print:hidden">
                    Preview — this is the signed document. Earlier or unsigned versions cannot print.
                </p>

                <PrintableArea>
                    <div className="relative border bg-white p-8 text-sm shadow print:shadow-none">
                        {/* C-5 — version-chain banners */}
                        {record.superseded_by_version && (
                            <div className="mb-3 rounded border-2 border-amber-500 bg-amber-50 px-3 py-2 text-center text-xs font-bold uppercase tracking-widest text-amber-700">
                                Superseded — see version {record.superseded_by_version}
                            </div>
                        )}
                        {record.amends_version && (
                            <div className="mb-3 rounded border-2 border-teal-600 bg-teal-50 px-3 py-2 text-center text-xs font-bold uppercase tracking-widest text-teal-800">
                                Amended — supersedes version {record.amends_version}
                                {record.amendment_reason ? ` · ${record.amendment_reason}` : ''}
                            </div>
                        )}

                        {/* Letterhead */}
                        <header className="flex items-start justify-between border-b-2 border-gray-900 pb-3">
                            <div>
                                {tenant?.company?.logo_url && (
                                <img src={tenant.company.logo_url} alt={tenant?.company?.name ?? 'Logo'}
                                    className="mb-1 h-12 object-contain" />
                            )}
                            <div className="text-lg font-bold">{tenant?.company?.name}</div>
                                <div className="text-xs text-gray-600">{tenant?.branch?.name}</div>
                                <div className="mt-1 text-[11px] uppercase tracking-widest text-gray-500">
                                    {DOC_TITLE[record.doc_type] ?? 'Operative Record'} · v{record.version}
                                    {order?.visit_number ? ` · Visit ${order.visit_number}` : ''}
                                </div>
                            </div>
                            <div className="text-right text-xs text-gray-600">
                                <div className="font-semibold text-gray-900">{procedure?.category}</div>
                                <div>{procedure?.name} <span className="font-mono text-[10px]">{procedure?.code}</span></div>
                            </div>
                        </header>

                        {/* C-1 — patient identifiers (or walk-in buyer) */}
                        <dl className="mt-3 flex flex-wrap gap-x-8 gap-y-1 text-sm">
                            <div className="flex gap-1.5"><dt className="text-gray-500">Patient</dt>
                                <dd className="font-semibold">{patient?.name}
                                    {patient?.walkin && <span className="ml-2 rounded bg-gray-100 px-1.5 py-0.5 text-[10px] font-bold uppercase">Walk-in — no file</span>}
                                </dd>
                            </div>
                            <div className="flex gap-1.5"><dt className="text-gray-500">MRN</dt><dd className="font-mono">{patient?.mrn ?? 'unregistered'}</dd></div>
                            <div className="flex gap-1.5"><dt className="text-gray-500">Sex</dt><dd>{patient?.sex ?? '—'}</dd></div>
                            <div className="flex gap-1.5"><dt className="text-gray-500">Age</dt><dd>{patient?.age ?? '—'}</dd></div>
                            <div className="flex gap-1.5"><dt className="text-gray-500">Performed</dt><dd>{procedure?.performed_at ?? '—'}</dd></div>
                        </dl>

                        {/* Procedure details */}
                        <dl className="mt-2 flex flex-wrap gap-x-8 gap-y-1 border-b border-gray-200 pb-2 text-sm">
                            {procedure?.site && <div className="flex gap-1.5"><dt className="text-gray-500">Site</dt><dd>{procedure.site}</dd></div>}
                            {procedure?.anesthesia && <div className="flex gap-1.5"><dt className="text-gray-500">Anaesthesia</dt><dd className="capitalize">{procedure.anesthesia}</dd></div>}
                            {procedure?.room && <div className="flex gap-1.5"><dt className="text-gray-500">Room</dt><dd>{procedure.room}</dd></div>}
                            {procedure?.indication && <div className="flex gap-1.5"><dt className="text-gray-500">Indication</dt><dd>{procedure.indication}</dd></div>}
                        </dl>
                        {order?.clinical_note && (
                            <p className="mt-2 text-xs text-gray-600"><span className="font-medium">Clinical note:</span> {order.clinical_note}</p>
                        )}
                        {(procedure?.consent_obtained || procedure?.consent_docs > 0) && (
                            <p className="mt-1 text-xs text-gray-600">
                                <span className="font-medium">Consent:</span>{' '}
                                {[
                                    procedure.consent_obtained
                                        ? `obtained and on file${procedure.consent_note ? ` — ${procedure.consent_note}` : ''}`
                                        : null,
                                    procedure.consent_docs > 0
                                        ? `${procedure.consent_docs} scanned form${procedure.consent_docs === 1 ? '' : 's'} archived`
                                        : null,
                                ].filter(Boolean).join(' · ')}
                            </p>
                        )}

                        {/* Record body */}
                        <section className="mt-5 space-y-4">
                            {record.technique && (
                                <div>
                                    <h3 className="text-[11px] font-bold uppercase tracking-widest text-gray-500">{L.technique}</h3>
                                    <p className="mt-1 whitespace-pre-wrap">{record.technique}</p>
                                </div>
                            )}
                            {record.findings && (
                                <div>
                                    <h3 className="text-[11px] font-bold uppercase tracking-widest text-gray-500">{L.findings}</h3>
                                    <p className="mt-1 whitespace-pre-wrap">{record.findings}</p>
                                </div>
                            )}
                            <div>
                                <h3 className="text-[11px] font-bold uppercase tracking-widest text-gray-500">{L.outcome}</h3>
                                <p className="mt-1 whitespace-pre-wrap font-medium">{record.outcome}</p>
                            </div>
                            {record.complications && (
                                <div>
                                    <h3 className="text-[11px] font-bold uppercase tracking-widest text-gray-500">{L.complications}</h3>
                                    <p className="mt-1 whitespace-pre-wrap">{record.complications}</p>
                                </div>
                            )}
                            {record.notes && (
                                <p className="border-t border-gray-200 pt-2 text-xs italic text-gray-600">{record.notes}</p>
                            )}
                        </section>

                        {/* C-9 — every hand that touched the case */}
                        <dl className="mt-6 grid grid-cols-2 gap-x-8 gap-y-1 border-t border-gray-200 pt-3 text-xs text-gray-600">
                            <div className="flex gap-1.5"><dt>Ordered by</dt><dd className="font-medium text-gray-900">{order?.ordered_by} · {order?.ordered_at}</dd></div>
                            {procedure?.performed_by && (
                                <div className="flex gap-1.5"><dt>Performed by</dt><dd className="font-medium text-gray-900">{procedure.performed_by} · {procedure.performed_at}</dd></div>
                            )}
                        </dl>

                        <footer className="mt-10 flex items-end justify-between">
                            <div className="text-xs text-gray-500">
                                Generated {formatDateTime(new Date().toISOString())}
                            </div>
                            <div className="flex gap-10">
                                <div className="text-center">
                                    <div className="w-52 border-b border-gray-900 pb-1">&nbsp;</div>
                                    <div className="mt-1 text-sm font-semibold">{record.reported_by}</div>
                                    <div className="text-[10px] uppercase tracking-wider text-gray-500">
                                        {L.signer} · {record.reported_at}
                                    </div>
                                </div>
                                <div className="text-center">
                                    <div className="w-52 border-b border-gray-900 pb-1">&nbsp;</div>
                                    <div className="mt-1 text-sm font-semibold">{record.approved_by}</div>
                                    <div className="text-[10px] uppercase tracking-wider text-gray-500">
                                        Approved by · {record.approved_at}
                                    </div>
                                </div>
                            </div>
                        </footer>
                    </div>
                </PrintableArea>

                <div className="mt-4 print:hidden">
                    <PrintButton label="Print record" />
                    <Button asChild variant="outline" className="ml-2">
                        <a href={url('procedure-room')}>Back to worklist</a>
                    </Button>
                </div>
            </div>
        </AppLayout>
    );
}
