import { usePage } from '@inertiajs/react';
import { FlaskConical } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { PrintableArea } from '@/src/components/printing/printable-area';
import { PrintButton } from '@/src/components/printing/print-button';
import { formatDateTime } from '@/src/lib/formatters';

/** B6.2 — the tube label: accession + two patient identifiers (name,
 *  MRN — DOB alongside, C-1) + the container colour so the right tube
 *  gets picked at the bedside. Printed sticky-label sized. */
export default function SampleLabel({ sample, patient, visit_number }) {
    const { tenant } = usePage().props;

    return (
        <AppLayout title={`Label ${sample.accession_number}`} description="Specimen container label">
            <div className="max-w-md">
                <div className="mb-4 flex items-center justify-between print:hidden">
                    <p className="text-sm text-muted-foreground">
                        Print and stick on the tube before leaving the bedside.
                    </p>
                    <PrintButton />
                </div>

                <PrintableArea>
                    <div className="border-2 border-gray-900 bg-white p-4 text-sm shadow print:shadow-none">
                        <header className="flex items-start justify-between border-b-2 border-gray-900 pb-2">
                            <div>
                                {tenant?.company?.logo_url && (
                                    <img src={tenant.company.logo_url} alt={tenant?.company?.name ?? 'Logo'}
                                        className="mb-1 h-7 object-contain" />
                                )}
                                <div className="text-[10px] uppercase tracking-widest text-gray-500">
                                    {tenant?.company?.name} · {tenant?.branch?.name}
                                </div>
                                <div className="font-mono text-xl font-black tracking-wide">
                                    {sample.accession_number}
                                </div>
                            </div>
                            <div className="text-right">
                                {sample.priority !== 'routine' && (
                                    <div className="inline-block rounded border-2 border-red-600 px-2 py-0.5 text-xs font-black uppercase text-red-600">
                                        {sample.priority}
                                    </div>
                                )}
                                <div className="mt-1 text-[10px] text-gray-500">
                                    {sample.collected_at ? formatDateTime(sample.collected_at) : ''}
                                </div>
                            </div>
                        </header>

                        {/* C-1 — two identifiers minimum */}
                        <div className="mt-2 border-b border-gray-300 pb-2">
                            <div className="text-base font-bold leading-tight">{patient?.name}</div>
                            <div className="flex flex-wrap gap-x-4 text-xs">
                                <span><span className="text-gray-500">MRN</span> <span className="font-mono font-semibold">{patient?.mrn}</span></span>
                                <span><span className="text-gray-500">DOB</span> {patient?.dob}</span>
                                <span><span className="text-gray-500">Sex</span> {patient?.sex ?? '—'}</span>
                            </div>
                            <div className="text-[10px] text-gray-500">{visit_number}</div>
                        </div>

                        <div className="mt-2 flex items-center justify-between text-xs">
                            <div className="flex items-center gap-1 font-semibold">
                                <FlaskConical className="h-4 w-4" />
                                {sample.container ?? '—'}
                            </div>
                            {sample.container_colour && (
                                <div className="rounded bg-gray-100 px-2 py-0.5 font-semibold">
                                    {sample.container_colour}
                                </div>
                            )}
                        </div>
                        <div className="text-xs text-gray-600">
                            {sample.specimen}{sample.method ? ` · ${sample.method}` : ''}
                        </div>

                        <div className="mt-2 border-t border-gray-300 pt-1.5 text-xs">
                            <span className="text-gray-500">Tests:</span>{' '}
                            {sample.tests.map((t) => t.name).join(' · ')}
                        </div>

                        <div className="mt-2 flex justify-between text-[10px] text-gray-500">
                            <span>Ordered: {sample.ordered_by ?? '—'}</span>
                            <span>Drawn: {sample.collected_by ?? '—'}</span>
                        </div>
                    </div>
                </PrintableArea>
            </div>
        </AppLayout>
    );
}
