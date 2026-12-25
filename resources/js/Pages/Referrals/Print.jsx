import { usePage } from '@inertiajs/react';
import { Ban, FileText } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { PrintableArea } from '@/src/components/printing/printable-area';
import { PrintButton } from '@/src/components/printing/print-button';
import { Button } from '@/src/components/ui/buttons';
import { formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

/** B5.10 — the printable referral letter: C-1 identifiers on the
 *  patient block, the frozen dx list + clinical summary in the body,
 *  C-9 issuing clinician + council number on the signature line. */
export default function Print({ letter, patient }) {
    const { tenant } = usePage().props;
    const cancelled = letter.status === 'cancelled';
    const draft = letter.status === 'draft';

    return (
        <AppLayout
            title={`Referral ${letter.number}`}
            description="Printable referral letter"
        >
            <div className="max-w-3xl">
                <p className="mb-4 text-sm text-muted-foreground print:hidden">
                    Preview — a draft letter becomes official once sent.
                </p>

                <PrintableArea>
                    <div className="relative border bg-white p-8 text-sm shadow print:shadow-none">
                        {(cancelled || draft) && (
                            <div className="pointer-events-none absolute inset-0 flex items-center justify-center">
                                <span className="flex rotate-[-20deg] items-center gap-2 rounded border-4 border-red-500 px-6 py-2 text-4xl font-black uppercase tracking-widest text-red-500/60">
                                    {cancelled ? <><Ban className="h-10 w-10" /> Cancelled</> : <><FileText className="h-10 w-10" /> Draft</>}
                                </span>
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
                                    Referral letter · {letter.number} · {formatDateTime(letter.sent_at ?? new Date().toISOString())}
                                </div>
                            </div>
                        </header>

                        {/* Address block */}
                        <div className="mt-4 text-sm">
                            <div className="text-[11px] uppercase tracking-wider text-gray-500">To</div>
                            <div className="font-semibold">The Medical Officer, {letter.to}</div>
                            {letter.to_location && <div className="text-gray-600">{letter.to_location}</div>}
                            {letter.specialty && (
                                <div className="mt-1">
                                    <span className="text-gray-500">Department:</span> {letter.specialty}
                                </div>
                            )}
                        </div>

                        {/* RE: — C-1 patient identifiers */}
                        <dl className="mt-4 flex flex-wrap gap-x-8 gap-y-1 border-y border-gray-300 py-2 text-sm">
                            <div className="flex gap-1.5"><dt className="text-gray-500">RE</dt><dd className="font-semibold">{patient?.name}</dd></div>
                            <div className="flex gap-1.5"><dt className="text-gray-500">MRN</dt><dd className="font-mono">{patient?.mrn}</dd></div>
                            <div className="flex gap-1.5"><dt className="text-gray-500">Sex</dt><dd>{patient?.sex ?? '—'}</dd></div>
                            <div className="flex gap-1.5"><dt className="text-gray-500">Age</dt><dd>{patient?.age ?? '—'}</dd></div>
                        </dl>

                        {/* Body */}
                        <div className="mt-4 space-y-3 text-sm leading-6">
                            <p>
                                I am referring the above-named patient to your facility
                                {letter.specialty ? ` (${letter.specialty})` : ''} for
                                {' '}<strong>{letter.reason}</strong>
                                {letter.reason_detail ? ` — ${letter.reason_detail}` : ''}.
                                {letter.urgency !== 'routine' && (
                                    <span className="font-semibold text-red-700">
                                        {' '}This referral is marked {letter.urgency.toUpperCase()}.
                                    </span>
                                )}
                            </p>

                            {letter.diagnoses.length > 0 && (
                                <div>
                                    <div className="text-[11px] uppercase tracking-wider text-gray-500">Diagnoses</div>
                                    <ul className="mt-1 list-disc pl-5">
                                        {letter.diagnoses.map((d) => <li key={d}>{d}</li>)}
                                    </ul>
                                </div>
                            )}

                            {letter.clinical_summary && (
                                <div>
                                    <div className="text-[11px] uppercase tracking-wider text-gray-500">Clinical summary</div>
                                    <p className="mt-1 whitespace-pre-wrap">{letter.clinical_summary}</p>
                                </div>
                            )}

                            <p>Kindly receive and manage. Thank you.</p>
                        </div>

                        {/* C-9 — issuing clinician signature block */}
                        <footer className="mt-10 flex items-end justify-between">
                            <div className="text-xs text-gray-500">
                                Generated {formatDateTime(new Date().toISOString())}
                            </div>
                            <div className="text-center">
                                <div className="w-56 border-b border-gray-900 pb-1">&nbsp;</div>
                                <div className="mt-1 text-sm font-semibold">{letter.issued_by}</div>
                                {letter.issuer_reg && (
                                    <div className="text-xs text-gray-600">Reg. No. {letter.issuer_reg}</div>
                                )}
                                <div className="text-[10px] uppercase tracking-wider text-gray-500">Referring clinician's signature</div>
                            </div>
                        </footer>
                    </div>
                </PrintableArea>

                <div className="mt-4 print:hidden">
                    <PrintButton label="Print letter" />
                    <Button asChild variant="outline" className="ml-2">
                        <a href={url('consultations')}>Back to worklist</a>
                    </Button>
                </div>
            </div>
        </AppLayout>
    );
}
