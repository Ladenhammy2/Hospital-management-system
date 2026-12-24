import { Bug, FileText, Stethoscope, Users } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { ReportToolbar } from '@/src/components/reports';
import { formatNumber } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

/** B14.2 — Morbidity report: the MoH disease × age-band return. A case
 *  is one encounter × code (attendances, not people); primary +
 *  provisional count, differential and withdrawn excluded. Free-text
 *  diagnoses can't join the ICD grid — separate register below. */
export default function Morbidity({ filters, report }) {
    const s = report.summary;
    const bands = report.bandLabels;

    return (
        <AppLayout
            title="Morbidity report"
            description="B14.2 — diagnosed cases by ICD-10 code, age band, and sex. Cases count attendances; primary + provisional only."
            breadcrumbs={[{ label: 'Reports', href: url('reports') }, { label: 'Morbidity report' }]}
        >
            <ReportToolbar
                route="reports/morbidity"
                filters={filters}
                export={{ cap: 'B14.2.export', url: 'reports/morbidity-export' }}
            />

            <div className="mb-4 grid grid-cols-2 gap-4 lg:grid-cols-5">
                <StatCard title="Cases" value={formatNumber(s.cases)} icon={Bug} />
                <StatCard title="Coded" value={formatNumber(s.coded_cases)} icon={FileText} />
                <StatCard title="Free-text" value={formatNumber(s.freetext_cases)} icon={FileText} />
                <StatCard title="Encounters" value={formatNumber(s.encounters)} icon={Stethoscope} />
                <StatCard title="Patients" value={formatNumber(s.patients)} icon={Users} />
            </div>

            <Section
                title="Disease × age band"
                description="One case per encounter per ICD code. Band columns follow the shared report_age_bands config."
            >
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="border-b text-left text-xs text-muted-foreground">
                                <th className="py-2 pr-2">ICD</th>
                                <th className="py-2 pr-2">Disease</th>
                                {bands.map((b) => <th key={b} className="py-2 text-right">{b}</th>)}
                                <th className="py-2 text-right">M</th>
                                <th className="py-2 text-right">F</th>
                                <th className="py-2 text-right">O</th>
                                <th className="py-2 text-right">Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            {report.grid.map((r) => (
                                <tr key={r.code} className="border-b last:border-0">
                                    <td className="py-2 pr-2 font-mono text-xs">{r.code}</td>
                                    <td className="py-2 pr-2 text-xs font-medium">{r.name}</td>
                                    {bands.map((b) => (
                                        <td key={b} className="py-2 text-right text-xs">{formatNumber(r.bands[b])}</td>
                                    ))}
                                    <td className="py-2 text-right text-xs">{formatNumber(r.male)}</td>
                                    <td className="py-2 text-right text-xs">{formatNumber(r.female)}</td>
                                    <td className="py-2 text-right text-xs">{formatNumber(r.other)}</td>
                                    <td className="py-2 text-right text-xs font-semibold">{formatNumber(r.total)}</td>
                                </tr>
                            ))}
                            {report.grid.length === 0 && (
                                <tr><td colSpan={bands.length + 6} className="py-4 text-center text-sm text-muted-foreground">No coded diagnoses in this window.</td></tr>
                            )}
                        </tbody>
                    </table>
                </div>
            </Section>

            <div className="mt-4 grid grid-cols-1 gap-4 lg:grid-cols-3">
                <div className="lg:col-span-2">
                    <Section
                        title="Free-text diagnoses"
                        description="Uncoded entries — excluded from the ICD grid; the data-quality signal to chase."
                    >
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b text-left text-xs text-muted-foreground">
                                    <th className="py-2">Recorded text</th>
                                    <th className="py-2 text-right">Cases</th>
                                </tr>
                            </thead>
                            <tbody>
                                {report.freetext.map((r) => (
                                    <tr key={r.text} className="border-b last:border-0">
                                        <td className="py-2 text-xs">{r.text}</td>
                                        <td className="py-2 text-right text-xs font-medium">{formatNumber(r.cases)}</td>
                                    </tr>
                                ))}
                                {report.freetext.length === 0 && (
                                    <tr><td colSpan={2} className="py-4 text-center text-sm text-muted-foreground">No free-text diagnoses in this window.</td></tr>
                                )}
                            </tbody>
                        </table>
                    </Section>
                </div>
                <Section title="By type" description="Primary vs provisional entries inside the window.">
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="border-b text-left text-xs text-muted-foreground">
                                <th className="py-2">Type</th>
                                <th className="py-2 text-right">Entries</th>
                            </tr>
                        </thead>
                        <tbody>
                            {report.byType.map((r) => (
                                <tr key={r.name} className="border-b last:border-0">
                                    <td className="py-2"><Badge variant={r.name === 'primary' ? 'default' : 'secondary'}>{r.name}</Badge></td>
                                    <td className="py-2 text-right text-xs font-medium">{formatNumber(r.count)}</td>
                                </tr>
                            ))}
                            {report.byType.length === 0 && (
                                <tr><td colSpan={2} className="py-4 text-center text-sm text-muted-foreground">None.</td></tr>
                            )}
                        </tbody>
                    </table>
                </Section>
            </div>
        </AppLayout>
    );
}
