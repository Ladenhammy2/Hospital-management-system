import { useEffect, useRef } from 'react';
import { usePage } from '@inertiajs/react';
import JsBarcode from 'jsbarcode';
import { AlertTriangle, Droplets, Printer, UserRound } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { PrintableArea } from '@/src/components/printing/printable-area';
import { PrintButton } from '@/src/components/printing/print-button';
import { Button } from '@/src/components/ui/buttons';
import { TAG_COLOURS } from '@/src/lib/constants';
import { formatDate } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

function Barcode({ value }) {
    const ref = useRef(null);
    useEffect(() => {
        if (ref.current && value) {
            JsBarcode(ref.current, value, {
                format: 'CODE128',
                displayValue: false,
                height: 48,
                margin: 0,
            });
        }
    }, [value]);
    return <svg ref={ref} className="h-12 w-full" />;
}

/** B1.6 — printable patient ID card: the MRN barcode is what triage,
 *  lab, pharmacy and billing scan to pull this record. */
export default function Card({ patient }) {
    const p = patient;
    const logo = usePage().props.tenant?.company?.logo_url;

    return (
        <AppLayout
            title={`ID card — ${p.full_name}`}
            description={`${p.mrn} · Print the card the front desk hands over — every downstream desk scans the barcode.`}
            breadcrumbs={[
                { label: 'Patients', href: url('patients') },
                { label: p.mrn, href: url(`patients/${p.id}`) },
                { label: 'ID card' },
            ]}
            actions={<PrintButton label="Print card" size="sm" />}
        >
            <div className="max-w-2xl">
                <p className="mb-4 text-sm text-muted-foreground print:hidden">
                    Preview — prints at card size. The barcode encodes the MRN exactly.
                </p>

                <PrintableArea>
                    {/* CR-80-ish landscape card */}
                    <div className="w-[340px] overflow-hidden rounded-xl border-2 border-gray-900 bg-white shadow print:shadow-none">
                        {/* Header strip — category colour */}
                        <div className={cn(
                            'flex items-center justify-between px-4 py-2',
                            TAG_COLOURS[p.category_colour] ?? 'bg-[#0d4f43]'
                        )}>
                            <span className="flex items-center gap-2 text-xs font-bold uppercase tracking-wider text-white">
                                {logo && (
                                    <span className="flex h-6 w-6 items-center justify-center rounded bg-white p-0.5">
                                        <img src={logo} alt="" className="h-full w-full object-contain" />
                                    </span>
                                )}
                                Patient ID Card
                            </span>
                            <span className="text-[10px] font-medium uppercase tracking-wider text-white/90">
                                {p.category ?? 'General'}
                            </span>
                        </div>

                        <div className="flex gap-4 p-4">
                            {/* Photo / avatar */}
                            <span className="flex h-24 w-20 shrink-0 items-center justify-center overflow-hidden rounded-lg border bg-gray-50">
                                {p.has_photo ? (
                                    <img src={url(`patients/${p.id}/photo`)} alt={p.full_name}
                                        className="h-full w-full object-cover" />
                                ) : (
                                    <UserRound className="h-10 w-10 text-gray-300" />
                                )}
                            </span>

                            <div className="min-w-0 flex-1">
                                <div className="truncate text-base font-bold leading-tight">{p.full_name}</div>
                                <dl className="mt-1 space-y-0.5 text-[11px] leading-tight text-gray-700">
                                    <div className="flex gap-1">
                                        <dt className="w-14 shrink-0 text-gray-500">Born</dt>
                                        <dd>{p.dob ? formatDate(p.dob) : '—'} ({p.age_label ?? '?'})</dd>
                                    </div>
                                    <div className="flex gap-1">
                                        <dt className="w-14 shrink-0 text-gray-500">Sex</dt>
                                        <dd>{p.gender ?? '—'}</dd>
                                    </div>
                                    <div className="flex gap-1">
                                        <dt className="w-14 shrink-0 text-gray-500">Blood</dt>
                                        <dd className="font-semibold">{p.blood_group ?? '—'}</dd>
                                    </div>
                                    <div className="flex gap-1">
                                        <dt className="w-14 shrink-0 text-gray-500">Phone</dt>
                                        <dd>{p.phone ?? '—'}</dd>
                                    </div>
                                </dl>
                                {p.is_unidentified && (
                                    <p className="mt-1 flex items-center gap-1 text-[10px] font-semibold text-amber-700">
                                        <AlertTriangle className="h-3 w-3" /> UNIDENTIFIED
                                    </p>
                                )}
                            </div>
                        </div>

                        {/* Barcode + MRN */}
                        <div className="border-t px-4 pb-3 pt-2">
                            <Barcode value={p.mrn} />
                            <div className="mt-1 text-center font-mono text-lg font-bold tracking-[0.2em]">
                                {p.mrn}
                            </div>
                        </div>
                    </div>
                </PrintableArea>

                <div className="mt-4 print:hidden">
                    <PrintButton label="Print card" />
                    <Button asChild variant="outline" className="ml-2">
                        <a href={url(`patients/${p.id}`)}>Back to profile</a>
                    </Button>
                </div>
            </div>
        </AppLayout>
    );
}
