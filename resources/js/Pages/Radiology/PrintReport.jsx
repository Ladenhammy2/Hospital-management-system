import { usePage } from '@inertiajs/react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { PrintableArea } from '@/src/components/printing/printable-area';
import { PrintButton } from '@/src/components/printing/print-button';
import { Button } from '@/src/components/ui/buttons';
import { formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

/** B7.5 — the printable radiology report: C-1 patient block, the
 *  study + all C-9 stamps (ordering clinician, radiographer,
 *  reporting + approving radiologist), and the C-5 banners when the
 *  version amends or has been superseded. */
export default function PrintReport({ report, study, stamps, patient, visit_number }) {
    const { tenant } = usePage().props;

    return (
        <AppLayout
            title={`Radiology report — ${study?.name ?? 'study'}`}
            description="Printable radiology report"
        >
            <div className="max-w-3xl">
                <p className="mb-4 text-sm text-muted-foreground print:hidden">
                    Preview — this is the signed report. Earlier or unsigned versions cannot print.
                </p>

                <PrintableArea>
                    <div className="relative border bg-white p-8 text-sm shadow print:shadow-none">
                        {/* C-5 — version-chain banners */}
                        {report.superseded_by_version && (
                            <div className="mb-3 rounded border-2 border-amber-500 bg-amber-50 px-3 py-2 text-center text-xs font-bold uppercase tracking-widest text-amber-700">
                                Superseded — see version {report.superseded_by_version}
                            </div>
                        )}
                        {report.amends_version && (
                            <div className="mb-3 rounded border-2 border-teal-600 bg-teal-50 px-3 py-2 text-center text-xs font-bold uppercase tracking-widest text-teal-800">
                                Amended — supersedes version {report.amends_version}
                                {report.amendment_reason ? ` · ${report.amendment_reason}` : ''}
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
                                    Radiology Report · v{report.version}
                                    {visit_number ? ` · Visit ${visit_number}` : ''}
                                </div>
                            </div>
                            <div className="text-right text-xs text-gray-600">
                                <div className="font-semibold text-gray-900">{study?.modality}</div>
                                <div>{study?.name} <span className="font-mono text-[10px]">{study?.code}</span></div>
                            </div>
                        </header>

                        {/* C-1 — patient identifiers */}
                        <dl className="mt-3 flex flex-wrap gap-x-8 gap-y-1 text-sm">
                            <div className="flex gap-1.5"><dt className="text-gray-500">Patient</dt><dd className="font-semibold">{patient?.name}</dd></div>
                            <div className="flex gap-1.5"><dt className="text-gray-500">MRN</dt><dd className="font-mono">{patient?.mrn}</dd></div>
                            <div className="flex gap-1.5"><dt className="text-gray-500">Sex</dt><dd>{patient?.sex ?? '—'}</dd></div>
                            <div className="flex gap-1.5"><dt className="text-gray-500">Age</dt><dd>{patient?.age ?? '—'}</dd></div>
                            <div className="flex gap-1.5"><dt className="text-gray-500">Reported</dt><dd>{report.reported_at ?? '—'}</dd></div>
                        </dl>

                        {/* Study details */}
                        <dl className="mt-2 flex flex-wrap gap-x-8 gap-y-1 border-b border-gray-200 pb-2 text-sm">
                            {study?.region && <div className="flex gap-1.5"><dt className="text-gray-500">Region</dt><dd>{study.region}</dd></div>}
                            {study?.side && <div className="flex gap-1.5"><dt className="text-gray-500">Side</dt><dd className="uppercase">{study.side}</dd></div>}
                            {study?.uses_contrast && <div className="flex gap-1.5"><dt className="text-gray-500">Contrast</dt><dd>Yes</dd></div>}
                            {study?.indication && <div className="flex gap-1.5"><dt className="text-gray-500">Indication</dt><dd>{study.indication}</dd></div>}
                            {study?.priority && study.priority !== 'routine' && (
                                <div className="flex gap-1.5"><dt className="text-gray-500">Priority</dt><dd className="font-semibold uppercase">{study.priority}</dd></div>
                            )}
                        </dl>
                        {study?.clinical_note && (
                            <p className="mt-2 text-xs text-gray-600"><span className="font-medium">Clinical note:</span> {study.clinical_note}</p>
                        )}

                        {/* Report body */}
                        <section className="mt-5 space-y-4">
                            {report.technique && (
                                <div>
                                    <h3 className="text-[11px] font-bold uppercase tracking-widest text-gray-500">Technique</h3>
                                    <p className="mt-1 whitespace-pre-wrap">{report.technique}</p>
                                </div>
                            )}
                            {report.findings && (
                                <div>
                                    <h3 className="text-[11px] font-bold uppercase tracking-widest text-gray-500">Findings</h3>
                                    <p className="mt-1 whitespace-pre-wrap">{report.findings}</p>
                                </div>
                            )}
                            <div>
                                <h3 className="text-[11px] font-bold uppercase tracking-widest text-gray-500">Impression</h3>
                                <p className="mt-1 whitespace-pre-wrap font-medium">{report.impression}</p>
                            </div>
                            {report.notes && (
                                <p className="border-t border-gray-200 pt-2 text-xs italic text-gray-600">{report.notes}</p>
                            )}
                            {report.image_count > 0 && (
                                <p className="text-xs text-gray-600">
                                    {report.image_count} image{report.image_count > 1 ? 's' : ''} attached to the electronic record
                                    ({report.image_names.join(', ')}).
                                </p>
                            )}
                        </section>

                        {/* C-9 — every hand that touched the study */}
                        <dl className="mt-6 grid grid-cols-2 gap-x-8 gap-y-1 border-t border-gray-200 pt-3 text-xs text-gray-600">
                            <div className="flex gap-1.5"><dt>Ordered by</dt><dd className="font-medium text-gray-900">{stamps?.ordered_by} · {stamps?.ordered_at}</dd></div>
                            {stamps?.performed_by && (
                                <div className="flex gap-1.5"><dt>Radiographer</dt><dd className="font-medium text-gray-900">{stamps.performed_by} · {stamps.performed_at}</dd></div>
                            )}
                        </dl>

                        <footer className="mt-10 flex items-end justify-between">
                            <div className="text-xs text-gray-500">
                                Generated {formatDateTime(new Date().toISOString())}
                            </div>
                            <div className="flex gap-10">
                                <div className="text-center">
                                    <div className="w-52 border-b border-gray-900 pb-1">&nbsp;</div>
                                    <div className="mt-1 text-sm font-semibold">{report.reported_by}</div>
                                    <div className="text-[10px] uppercase tracking-wider text-gray-500">
                                        Reporting radiologist · {report.reported_at}
                                    </div>
                                </div>
                                <div className="text-center">
                                    <div className="w-52 border-b border-gray-900 pb-1">&nbsp;</div>
                                    <div className="mt-1 text-sm font-semibold">{report.approved_by}</div>
                                    <div className="text-[10px] uppercase tracking-wider text-gray-500">
                                        Approved by · {report.approved_at}
                                    </div>
                                </div>
                            </div>
                        </footer>
                    </div>
                </PrintableArea>

                <div className="mt-4 print:hidden">
                    <PrintButton label="Print report" />
                    <Button asChild variant="outline" className="ml-2">
                        <a href={url('radiology')}>Back to worklist</a>
                    </Button>
                </div>
            </div>
        </AppLayout>
    );
}
