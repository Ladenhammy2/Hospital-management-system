import { usePage } from '@inertiajs/react';
import { FlaskConical, Lock, TriangleAlert } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { PrintableArea } from '@/src/components/printing/printable-area';
import { PrintButton } from '@/src/components/printing/print-button';

const FLAG_TEXT = {
    low: 'LOW', high: 'HIGH',
    critical_low: 'CRITICAL LOW', critical_high: 'CRITICAL HIGH',
};
const FLAG_CLS = {
    low: 'text-amber-700', high: 'text-amber-700',
    critical_low: 'font-black text-red-700', critical_high: 'font-black text-red-700',
};

/** B6.7 — the printable lab report: released results only (the C-6
 *  gate is enforced server-side — this page 404s on unreleased
 *  versions). Patient identifiers, accession, flags, the range text
 *  snapshot that flagged each value (D-8), and the ordering ↔
 *  performing signature pair (C-9). */
export default function ResultReport({ report, patient, visit_number, values }) {
    const { tenant } = usePage().props;

    return (
        <AppLayout title={`Report — ${report.test}`} description="Laboratory result report">
            <div className="max-w-2xl">
                <div className="mb-4 flex items-center justify-between print:hidden">
                    <p className="text-sm text-muted-foreground">
                        Released {report.released_at} · version {report.version}
                        {report.amends_version ? ` (supersedes v${report.amends_version})` : ''}
                    </p>
                    <PrintButton label="Print report" />
                </div>

                <PrintableArea>
                    <div className="border-2 border-gray-900 bg-white p-6 text-sm shadow print:shadow-none">
                        <header className="flex items-start justify-between border-b-2 border-gray-900 pb-3">
                            <div>
                                {tenant?.company?.logo_url && (
                                    <img src={tenant.company.logo_url} alt={tenant?.company?.name ?? 'Logo'}
                                        className="mb-1 h-10 object-contain" />
                                )}
                                <div className="flex items-center gap-2 text-xs uppercase tracking-widest text-gray-500">
                                    <FlaskConical className="h-4 w-4" /> Laboratory report
                                </div>
                                <div className="mt-0.5 text-lg font-bold">
                                    {tenant?.company?.name} · {tenant?.branch?.name}
                                </div>
                            </div>
                            <div className="text-right text-xs">
                                <div className="font-mono font-semibold">{report.accession ?? '—'}</div>
                                <div className="text-gray-500">v{report.version}</div>
                                {report.priority !== 'routine' && (
                                    <div className="mt-1 inline-block rounded border-2 border-red-600 px-2 py-0.5 font-black uppercase text-red-600">
                                        {report.priority}
                                    </div>
                                )}
                            </div>
                        </header>

                        {/* C-1 — patient identifiers */}
                        <div className="mt-3 grid grid-cols-2 gap-x-6 border-b border-gray-300 pb-3">
                            <div>
                                <div className="text-[10px] uppercase tracking-wide text-gray-500">Patient</div>
                                <div className="font-bold">{patient?.name}</div>
                                <div className="text-xs">
                                    MRN <span className="font-mono font-semibold">{patient?.mrn}</span>
                                    {' · '}DOB {patient?.dob} · {patient?.sex} · {patient?.age}
                                </div>
                            </div>
                            <div className="text-right">
                                <div className="text-[10px] uppercase tracking-wide text-gray-500">Visit</div>
                                <div className="font-semibold">{visit_number}</div>
                                <div className="text-xs text-gray-500">Ordered {report.ordered_at} by {report.ordered_by}</div>
                            </div>
                        </div>

                        <div className="mt-3">
                            <div className="text-[10px] uppercase tracking-wide text-gray-500">Test</div>
                            <div className="text-base font-bold">
                                {report.test} <span className="text-xs font-normal text-gray-500">{report.code}</span>
                                {report.restricted && (
                                    <span className="ml-2 inline-flex items-center gap-1 rounded bg-gray-100 px-2 py-0.5 text-[10px] font-semibold text-gray-600">
                                        <Lock className="h-3 w-3" /> RESTRICTED
                                    </span>
                                )}
                            </div>
                        </div>

                        <table className="mt-3 w-full border-collapse text-sm">
                            <thead>
                                <tr className="border-b-2 border-gray-900 text-left text-[10px] uppercase tracking-wide text-gray-500">
                                    <th className="py-1.5 pr-2 font-medium">Analyte</th>
                                    <th className="py-1.5 pr-2 font-medium">Result</th>
                                    <th className="py-1.5 pr-2 font-medium">Unit</th>
                                    <th className="py-1.5 pr-2 font-medium">Flag</th>
                                    <th className="py-1.5 font-medium">Reference range</th>
                                </tr>
                            </thead>
                            <tbody>
                                {values.map((v, i) => (
                                    <tr key={i} className="border-b border-gray-200 last:border-0">
                                        <td className="py-2 pr-2">{v.parameter}</td>
                                        <td className={`py-2 pr-2 font-semibold ${FLAG_CLS[v.flag] ?? ''}`}>
                                            {v.value}
                                        </td>
                                        <td className="py-2 pr-2 text-xs text-gray-600">{v.unit ?? '—'}</td>
                                        <td className={`py-2 pr-2 text-xs font-bold ${FLAG_CLS[v.flag] ?? ''}`}>
                                            {v.flag !== 'normal' ? FLAG_TEXT[v.flag] : ''}
                                        </td>
                                        <td className="py-2 text-xs text-gray-600">{v.ref_range_used ?? '—'}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>

                        {values.some((v) => v.flag.startsWith('critical')) && (
                            <div className="mt-3 flex items-center gap-2 rounded border-2 border-red-600 bg-red-50 px-3 py-2 text-xs font-bold text-red-700">
                                <TriangleAlert className="h-4 w-4" />
                                CRITICAL VALUE — the ordering clinician has been alerted.
                            </div>
                        )}

                        {report.amends_version && (
                            <p className="mt-2 text-xs italic text-amber-700">
                                Amended report — supersedes version {report.amends_version}.
                                Reason: {report.amendment_reason}
                            </p>
                        )}
                        {report.notes && (
                            <p className="mt-2 border-t border-gray-200 pt-2 text-xs italic text-gray-600">
                                Note: {report.notes}
                            </p>
                        )}

                        <footer className="mt-4 grid grid-cols-3 gap-4 border-t-2 border-gray-900 pt-3 text-[11px] text-gray-600">
                            <div>
                                <div className="font-semibold text-gray-800">Performed by</div>
                                <div>{report.entered_by}</div>
                                <div>{report.entered_at}</div>
                            </div>
                            <div>
                                <div className="font-semibold text-gray-800">Validated by</div>
                                <div>{report.validated_by}</div>
                                <div>{report.validated_at}</div>
                            </div>
                            <div>
                                <div className="font-semibold text-gray-800">Released by</div>
                                <div>{report.released_by}</div>
                                <div>{report.released_at}</div>
                            </div>
                        </footer>
                    </div>
                </PrintableArea>
            </div>
        </AppLayout>
    );
}
