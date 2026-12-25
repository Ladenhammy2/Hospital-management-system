import { usePage } from '@inertiajs/react';
import { Ban } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { PrintableArea } from '@/src/components/printing/printable-area';
import { PrintButton } from '@/src/components/printing/print-button';
import { Button } from '@/src/components/ui/buttons';
import { formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

/** B5.6 — the printable Rx sheet: C-1 identifiers on the patient
 *  block, C-9 prescriber + council number on the signature line. */
export default function Print({ rx, patient, visit_number, items }) {
    const { tenant } = usePage().props;
    const cancelled = rx.status === 'cancelled';

    return (
        <AppLayout
            title={`Prescription #${rx.id}`}
            description="Printable prescription"
        >
            <div className="max-w-3xl">
                <p className="mb-4 text-sm text-muted-foreground print:hidden">
                    Preview — sign before printing so the pharmacy accepts it.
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

                        {/* Letterhead + Rx marks */}
                        <header className="flex items-start justify-between border-b-2 border-gray-900 pb-3">
                            <div>
                                {tenant?.company?.logo_url && (
                                <img src={tenant.company.logo_url} alt={tenant?.company?.name ?? 'Logo'}
                                    className="mb-1 h-12 object-contain" />
                            )}
                            <div className="text-lg font-bold">{tenant?.company?.name}</div>
                                <div className="text-xs text-gray-600">{tenant?.branch?.name}</div>
                                <div className="mt-1 text-[11px] uppercase tracking-widest text-gray-500">
                                    Prescription · Rx #{rx.id}
                                    {visit_number ? ` · Visit ${visit_number}` : ''}
                                </div>
                            </div>
                            <div className="text-4xl font-black text-gray-900">℞</div>
                        </header>

                        {/* C-1 — patient identifiers */}
                        <dl className="mt-3 flex flex-wrap gap-x-8 gap-y-1 text-sm">
                            <div className="flex gap-1.5"><dt className="text-gray-500">Patient</dt><dd className="font-semibold">{patient?.name}</dd></div>
                            <div className="flex gap-1.5"><dt className="text-gray-500">MRN</dt><dd className="font-mono">{patient?.mrn}</dd></div>
                            <div className="flex gap-1.5"><dt className="text-gray-500">Sex</dt><dd>{patient?.sex ?? '—'}</dd></div>
                            <div className="flex gap-1.5"><dt className="text-gray-500">Age</dt><dd>{patient?.age ?? '—'}</dd></div>
                            <div className="flex gap-1.5"><dt className="text-gray-500">Date</dt><dd>{rx.signed_at ? formatDateTime(rx.signed_at) : '—'}</dd></div>
                        </dl>

                        {/* Items */}
                        <table className="mt-5 w-full text-sm">
                            <thead>
                                <tr className="border-b text-left text-[11px] uppercase tracking-wider text-gray-500">
                                    <th className="py-1 pr-2">#</th>
                                    <th className="py-1 pr-2">Medicine</th>
                                    <th className="py-1 pr-2">Directions</th>
                                    <th className="py-1 pr-2">Indication</th>
                                </tr>
                            </thead>
                            <tbody>
                                {items.map((i, n) => (
                                    <tr key={n} className="border-b border-gray-200 align-top">
                                        <td className="py-2 pr-2 text-gray-500">{n + 1}</td>
                                        <td className="py-2 pr-2 font-medium">
                                            {i.drug}
                                            {i.controlled && <span className="ml-1 text-[10px] font-bold text-red-600">(CONTROLLED)</span>}
                                        </td>
                                        <td className="py-2 pr-2">{i.dose}</td>
                                        <td className="py-2 pr-2 text-gray-600">{i.indication ?? '—'}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>

                        {/* C-9 — prescriber signature block */}
                        <footer className="mt-10 flex items-end justify-between">
                            <div className="text-xs text-gray-500">
                                Generated {formatDateTime(new Date().toISOString())}
                            </div>
                            <div className="text-center">
                                <div className="w-56 border-b border-gray-900 pb-1">&nbsp;</div>
                                <div className="mt-1 text-sm font-semibold">{rx.signed_by}</div>
                                {rx.prescriber_reg && (
                                    <div className="text-xs text-gray-600">Reg. No. {rx.prescriber_reg}</div>
                                )}
                                <div className="text-[10px] uppercase tracking-wider text-gray-500">Prescriber's signature</div>
                            </div>
                        </footer>
                    </div>
                </PrintableArea>

                <div className="mt-4 print:hidden">
                    <PrintButton label="Print prescription" />
                    <Button asChild variant="outline" className="ml-2">
                        <a href={url('consultations')}>Back to worklist</a>
                    </Button>
                </div>
            </div>
        </AppLayout>
    );
}
