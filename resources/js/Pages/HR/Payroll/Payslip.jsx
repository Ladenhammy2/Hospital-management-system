import { Link, router } from '@inertiajs/react';
import { Printer } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatCurrency } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const money = (v) => formatCurrency(v ?? 0);
const row = (label, value, strong = false) => (
    <div className={`flex items-center justify-between py-1.5 ${strong ? 'border-t font-semibold' : ''}`}>
        <span className={strong ? '' : 'text-muted-foreground'}>{label}</span>
        <span className="font-mono">{money(value)}</span>
    </div>
);

/** B13.4 — payslip detail. Earnings/deductions are the frozen snapshot
 *  taken at calculation (D-8); the print view counts copies (F-9). */
export default function PayslipView({ payslip, profile }) {
    const { can } = usePermissions();
    const p = payslip;
    const ownRun = p.run;

    return (
        <AppLayout
            title={`Payslip ${p.payslip_number}`}
            description={`${p.staff?.name} · ${ownRun?.period_month}`}
            breadcrumbs={[
                { label: 'HR' },
                ...(can('B13.4.view') ? [{ label: 'Payroll', href: url('hr/payroll') }, { label: ownRun?.run_number, href: url(`hr/payroll/${p.payroll_run_id}`) }] : [{ label: 'My Payslips', href: url('hr/my-payslips') }]),
                { label: p.payslip_number },
            ]}
            actions={
                <div className="flex items-center gap-2">
                    <Badge variant={p.status === 'paid' ? 'success' : p.status === 'approved' ? 'secondary' : 'warning'}>{p.status}</Badge>
                    <Button size="sm" onClick={() => router.get(url(`hr/payroll/payslips/${p.id}/print`))}>
                        <Printer className="mr-1 h-4 w-4" /> Print{p.printed_count > 0 ? ` (#${p.printed_count + 1} → COPY)` : ''}
                    </Button>
                </div>
            }
        >
            <div className="mx-auto max-w-3xl">
                <Section>
                    <div className="mb-6 flex items-start justify-between border-b pb-4">
                        <div>
                            <h2 className="text-xl font-bold">{p.staff?.name}</h2>
                            <div className="text-sm text-muted-foreground">
                                {p.staff?.code}{p.staff?.department ? ` · ${p.staff.department.name}` : ''}
                            </div>
                            <div className="mt-1 text-sm">Period: <span className="font-medium">{ownRun?.period_month}</span> · Run <span className="font-mono">{ownRun?.run_number}</span></div>
                        </div>
                        <div className="text-right text-sm">
                            <div className="font-mono font-bold">{p.payslip_number}</div>
                            {profile?.bank_name && <div className="text-muted-foreground">{profile.bank_name} {profile.bank_account}</div>}
                            {profile?.tax_pin && <div className="text-muted-foreground">PIN {profile.tax_pin}</div>}
                        </div>
                    </div>

                    <div className="grid gap-8 sm:grid-cols-2">
                        <div>
                            <h3 className="mb-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Earnings</h3>
                            {row('Base salary', p.base_salary)}
                            {(p.allowances ?? []).map((a, i) => row(a.name, a.amount, false))}
                            {p.overtime_pay > 0 && row(`Overtime (${p.overtime_hours}h)`, p.overtime_pay)}
                            {row('Gross pay', p.gross_pay, true)}
                        </div>
                        <div>
                            <h3 className="mb-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Deductions</h3>
                            {(p.deductions ?? []).map((d, i) => row(d.name, d.amount, false))}
                            {row('Total deductions', p.deductions_total, true)}
                        </div>
                    </div>

                    <div className="mt-8 flex items-center justify-between rounded-md bg-muted/50 px-4 py-3">
                        <div className="text-sm text-muted-foreground">
                            Days — worked {p.days_worked} · absent {p.days_absent} · leave {p.days_leave}
                        </div>
                        <div className="text-right">
                            <div className="text-xs uppercase text-muted-foreground">Net pay</div>
                            <div className="text-2xl font-bold">{money(p.net_pay)}</div>
                        </div>
                    </div>
                </Section>
            </div>
        </AppLayout>
    );
}
