import { usePage } from '@inertiajs/react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { PrintableArea } from '@/src/components/printing/printable-area';
import { PrintButton } from '@/src/components/printing/print-button';
import { Button } from '@/src/components/ui/buttons';
import { formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const DOC_TITLE = { op_note: 'Operative note', anaesthesia: 'Anaesthesia record' };
const DOC_STATE = (d) => {
    if (!d?.status) return 'Not recorded';
    if (d.approved) return `Approved · v${d.version}`;
    if (d.status === 'amended') return `Amended — superseded · v${d.version}`;
    return `${d.status === 'final' ? 'Final — awaiting approval' : 'Draft'} · v${d.version}`;
};

/** B4.9 — the printable procedure sheet: the performed line's
 *  operational document — order + scheduling + performance + consent
 *  and archived scans (B4.11) + materials used (B4.10) + the document
 *  pipeline's position (B4.8). Prints for any line in the done set; the
 *  signed operative record prints separately once approved. */
export default function PrintSheet({ item, procedure, materials, documents, order, patient }) {
    const { tenant } = usePage().props;

    return (
        <AppLayout
            title={`Procedure Sheet — ${procedure?.name ?? 'procedure'}`}
            description="Printable procedure sheet"
        >
            <div className="max-w-3xl">
                <p className="mb-4 text-sm text-muted-foreground print:hidden">
                    Preview — the performed-procedure sheet. The signed operative record prints separately.
                </p>

                <PrintableArea>
                    <div className="relative border bg-white p-8 text-sm shadow print:shadow-none">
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
                                    Procedure sheet · Item #{item?.id}
                                    {order?.visit_number ? ` · Visit ${order.visit_number}` : ''}
                                </div>
                            </div>
                            <div className="text-right text-xs text-gray-600">
                                <div className="font-semibold uppercase text-gray-900">{item?.status}</div>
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
                            <div className="flex gap-1.5"><dt className="text-gray-500">Priority</dt><dd className="uppercase">{order?.priority ?? 'routine'}</dd></div>
                        </dl>

                        {/* Procedure details */}
                        <dl className="mt-2 flex flex-wrap gap-x-8 gap-y-1 border-b border-gray-200 pb-2 text-sm">
                            {procedure?.site && <div className="flex gap-1.5"><dt className="text-gray-500">Site</dt><dd>{procedure.site}</dd></div>}
                            {procedure?.anesthesia && <div className="flex gap-1.5"><dt className="text-gray-500">Anaesthesia</dt><dd className="capitalize">{procedure.anesthesia}</dd></div>}
                            {procedure?.room && <div className="flex gap-1.5"><dt className="text-gray-500">Room</dt><dd>{procedure.room}</dd></div>}
                            {procedure?.scheduled_for && <div className="flex gap-1.5"><dt className="text-gray-500">Scheduled</dt><dd>{procedure.scheduled_for}</dd></div>}
                            {procedure?.indication && <div className="flex gap-1.5"><dt className="text-gray-500">Indication</dt><dd>{procedure.indication}</dd></div>}
                        </dl>
                        {order?.clinical_note && (
                            <p className="mt-2 text-xs text-gray-600"><span className="font-medium">Clinical note:</span> {order.clinical_note}</p>
                        )}

                        {/* Performance */}
                        <section className="mt-4">
                            <h3 className="text-[11px] font-bold uppercase tracking-widest text-gray-500">Performance</h3>
                            <dl className="mt-1 flex flex-wrap gap-x-8 gap-y-1 text-sm">
                                {item?.started_at && <div className="flex gap-1.5"><dt className="text-gray-500">Started</dt><dd>{item.started_at}</dd></div>}
                                <div className="flex gap-1.5"><dt className="text-gray-500">Performed by</dt>
                                    <dd>{procedure?.performed_by ?? '—'}{procedure?.performed_at ? ` · ${procedure.performed_at}` : ''}</dd></div>
                            </dl>
                            {item?.perform_note && (
                                <p className="mt-1 whitespace-pre-wrap text-sm italic">“{item.perform_note}”</p>
                            )}
                        </section>

                        {/* Consent — flag + archived scans (either renders the line) */}
                        {(procedure?.consent_obtained || procedure?.consent_docs > 0) && (
                            <p className="mt-2 text-xs text-gray-600">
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

                        {/* B4.10 — materials used */}
                        {materials?.length > 0 && (
                            <section className="mt-4">
                                <h3 className="text-[11px] font-bold uppercase tracking-widest text-gray-500">Materials used</h3>
                                <table className="mt-1 w-full text-sm">
                                    <thead>
                                        <tr className="border-b border-gray-300 text-left text-[10px] uppercase tracking-wider text-gray-500">
                                            <th className="py-1">Item</th>
                                            <th className="py-1 text-right">Qty</th>
                                            <th className="py-1 text-right">Stock</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {materials.map((m) => (
                                            <tr key={m.drug_id} className="border-b border-gray-100">
                                                <td className="py-1">{m.drug}</td>
                                                <td className="py-1 text-right font-mono">{m.qty_used}</td>
                                                <td className="py-1 text-right text-xs text-gray-500">
                                                    {m.stock_short ? 'stock short — reconcile' : 'deducted'}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </section>
                        )}

                        {/* B4.8 — document pipeline position (state, never body) */}
                        <section className="mt-4">
                            <h3 className="text-[11px] font-bold uppercase tracking-widest text-gray-500">Operative documents</h3>
                            <ul className="mt-1 space-y-0.5 text-sm">
                                {documents?.map((d) => (
                                    <li key={d.doc_type} className="flex justify-between">
                                        <span>{DOC_TITLE[d.doc_type] ?? d.doc_type}</span>
                                        <span className={d.approved ? 'font-medium text-gray-900' : 'text-gray-500'}>
                                            {DOC_STATE(d)}
                                        </span>
                                    </li>
                                ))}
                            </ul>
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
                                    <div className="mt-1 text-sm font-semibold">{procedure?.performed_by ?? ' '}</div>
                                    <div className="text-[10px] uppercase tracking-wider text-gray-500">
                                        Performing clinician · {procedure?.performed_at}
                                    </div>
                                </div>
                                <div className="text-center">
                                    <div className="w-52 border-b border-gray-900 pb-1">&nbsp;</div>
                                    <div className="mt-1 text-sm font-semibold">&nbsp;</div>
                                    <div className="text-[10px] uppercase tracking-wider text-gray-500">
                                        Reviewed by
                                    </div>
                                </div>
                            </div>
                        </footer>
                    </div>
                </PrintableArea>

                <div className="mt-4 print:hidden">
                    <PrintButton label="Print sheet" />
                    <Button asChild variant="outline" className="ml-2">
                        <a href={url('procedure-room')}>Back to worklist</a>
                    </Button>
                </div>
            </div>
        </AppLayout>
    );
}
