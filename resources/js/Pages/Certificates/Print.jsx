import { usePage } from '@inertiajs/react';
import { Ban } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { PrintableArea } from '@/src/components/printing/printable-area';
import { PrintButton } from '@/src/components/printing/print-button';
import { Button } from '@/src/components/ui/buttons';
import { formatDate, formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

/** B5.11 — the printable medical certificate: C-1 identifiers on the
 *  patient block, the issuer's own body copy + frozen dx disclosure,
 *  C-9 issuing clinician + council number on the signature line. */
export default function Print({ certificate, patient }) {
    const { tenant } = usePage().props;
    const cancelled = certificate.status === 'cancelled';

    return (
        <AppLayout
            title={`Certificate ${certificate.number}`}
            description="Printable medical certificate"
        >
            <div className="max-w-3xl">
                <p className="mb-4 text-sm text-muted-foreground print:hidden">
                    Preview — a cancelled certificate prints behind its watermark.
                </p>

                <PrintableArea>
                    <div className="relative border bg-white p-8 text-sm shadow print:shadow-none">
                        {cancelled && (
                            <div className="pointer-events-none absolute inset-0 flex items-center justify-center">
                                <span className="flex rotate-[-20deg] items-center gap-2 rounded border-4 border-red-500 px-6 py-2 text-4xl font-black uppercase tracking-widest text-red-500/60">
                                    <Ban className="h-10 w-10" /> Cancelled
                                </span>
                            </div>
                        )}

                        {/* Letterhead */}
                        <header className="border-b-2 border-gray-900 pb-3 text-center">
                            {tenant?.company?.logo_url && (
                                <img src={tenant.company.logo_url} alt={tenant?.company?.name ?? 'Logo'}
                                    className="mx-auto mb-1 h-12 object-contain" />
                            )}
                            <div className="text-lg font-bold">{tenant?.company?.name}</div>
                            <div className="text-xs text-gray-600">{tenant?.branch?.name}</div>
                            <div className="mt-1 text-[11px] uppercase tracking-widest text-gray-500">
                                {certificate.type} certificate · {certificate.number} · {formatDateTime(certificate.issued_at ?? new Date().toISOString())}
                            </div>
                            <div className="mt-2 text-base font-bold uppercase tracking-wide underline underline-offset-4">
                                {certificate.title}
                            </div>
                        </header>

                        {/* RE: — C-1 patient identifiers */}
                        <dl className="mt-4 flex flex-wrap justify-center gap-x-8 gap-y-1 border-b border-gray-300 pb-2 text-sm">
                            <div className="flex gap-1.5"><dt className="text-gray-500">RE</dt><dd className="font-semibold">{patient?.name}</dd></div>
                            <div className="flex gap-1.5"><dt className="text-gray-500">MRN</dt><dd className="font-mono">{patient?.mrn}</dd></div>
                            <div className="flex gap-1.5"><dt className="text-gray-500">Sex</dt><dd>{patient?.sex ?? '—'}</dd></div>
                            <div className="flex gap-1.5"><dt className="text-gray-500">Age</dt><dd>{patient?.age ?? '—'}</dd></div>
                        </dl>

                        {/* Body */}
                        <div className="mt-4 space-y-3 text-sm leading-6">
                            <p className="whitespace-pre-wrap">{certificate.body}</p>

                            {certificate.validity && (
                                <p>
                                    Rest period: <strong>{formatDate(certificate.valid_from)}</strong>
                                    {' '}to <strong>{formatDate(certificate.valid_to)}</strong> inclusive.
                                </p>
                            )}

                            {certificate.diagnoses.length > 0 && (
                                <div>
                                    <div className="text-[11px] uppercase tracking-wider text-gray-500">Diagnoses</div>
                                    <ul className="mt-1 list-disc pl-5">
                                        {certificate.diagnoses.map((d) => <li key={d}>{d}</li>)}
                                    </ul>
                                </div>
                            )}
                        </div>

                        {/* C-9 — issuing clinician signature block */}
                        <footer className="mt-10 flex items-end justify-between">
                            <div className="text-xs text-gray-500">
                                Generated {formatDateTime(new Date().toISOString())}
                            </div>
                            <div className="text-center">
                                <div className="w-56 border-b border-gray-900 pb-1">&nbsp;</div>
                                <div className="mt-1 text-sm font-semibold">{certificate.issued_by}</div>
                                {certificate.issuer_reg && (
                                    <div className="text-xs text-gray-600">Reg. No. {certificate.issuer_reg}</div>
                                )}
                                <div className="text-[10px] uppercase tracking-wider text-gray-500">Issuing clinician's signature</div>
                            </div>
                        </footer>
                    </div>
                </PrintableArea>

                <div className="mt-4 print:hidden">
                    <PrintButton label="Print certificate" />
                    <Button asChild variant="outline" className="ml-2">
                        <a href={url('consultations')}>Back to worklist</a>
                    </Button>
                </div>
            </div>
        </AppLayout>
    );
}
