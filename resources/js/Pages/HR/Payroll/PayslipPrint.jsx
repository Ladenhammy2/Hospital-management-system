import { useEffect } from 'react';
import { Head } from '@inertiajs/react';
import { PrintFootnote, PrintLetterhead } from '@/src/components/printing/print-furniture';
import { formatCurrency, formatDate } from '@/src/lib/formatters';

const money = (v) => formatCurrency(v ?? 0);

/** B13.4 — printable payslip (bare page, auto-print). Reprints after the
 *  first carry a COPY / DUPLICATE mark (F-9 print counter). */
export default function PayslipPrint({ payslip, isCopy, profile, company, template }) {
    useEffect(() => {
        const t = setTimeout(() => window.print(), 400);
        return () => clearTimeout(t);
    }, []);

    const p = payslip;
    const earnings = [
        ['Base salary', p.base_salary],
        ...(p.allowances ?? []).map((a) => [a.name, a.amount]),
        ...(p.overtime_pay > 0 ? [[`Overtime (${p.overtime_hours}h)`, p.overtime_pay]] : []),
    ];
    const deductions = (p.deductions ?? []).map((d) => [d.name, d.amount]);

    return (
        <div className="min-h-screen bg-white p-8 text-black print:p-0">
            <Head title={`Payslip ${p.payslip_number}`} />

            <div className="mx-auto max-w-3xl rounded-lg border p-8 print:border-none">
                <PrintLetterhead template={template} />

                <div className="flex items-start justify-between border-b-2 border-black pb-4">
                    <div>
                        <h1 className="text-2xl font-bold uppercase tracking-wider">Payslip</h1>
                        <div className="text-sm">{company?.name ?? 'Clinic'}{company?.code ? ` (${company.code})` : ''}</div>
                    </div>
                    <div className="text-right">
                        <div className="font-mono text-lg font-bold">{p.payslip_number}</div>
                        <div className="text-sm">Period: {p.run?.period_month} · Run {p.run?.run_number}</div>
                        {isCopy && (
                            <div className="mt-1 inline-block rounded border border-red-600 px-2 py-0.5 text-xs font-bold uppercase text-red-600">
                                COPY / DUPLICATE (Print #{p.printed_count})
                            </div>
                        )}
                    </div>
                </div>

                <div className="my-5 grid grid-cols-2 gap-6 text-sm">
                    <div>
                        <div className="text-xs uppercase text-gray-500">Employee</div>
                        <div className="text-base font-bold">{p.staff?.name}</div>
                        <div className="text-gray-600">{p.staff?.code}{p.staff?.department ? ` · ${p.staff.department.name}` : ''}</div>
                    </div>
                    <div className="text-right">
                        {profile?.bank_name && <div>{profile.bank_name} — {profile.bank_account}</div>}
                        {profile?.tax_pin && <div>KRA PIN: {profile.tax_pin}</div>}
                        <div className="text-gray-600">Printed {formatDate(new Date().toISOString())}</div>
                    </div>
                </div>

                <div className="grid grid-cols-2 gap-8 text-sm">
                    <table className="w-full">
                        <thead><tr className="border-b text-left"><th className="py-1">Earnings</th><th className="py-1 text-right">Amount</th></tr></thead>
                        <tbody>
                            {earnings.map(([n, a], i) => (
                                <tr key={i} className="border-b border-dashed"><td className="py-1.5">{n}</td><td className="py-1.5 text-right font-mono">{money(a)}</td></tr>
                            ))}
                            <tr className="font-bold"><td className="py-1.5">Gross pay</td><td className="py-1.5 text-right font-mono">{money(p.gross_pay)}</td></tr>
                        </tbody>
                    </table>
                    <table className="w-full">
                        <thead><tr className="border-b text-left"><th className="py-1">Deductions</th><th className="py-1 text-right">Amount</th></tr></thead>
                        <tbody>
                            {deductions.map(([n, a], i) => (
                                <tr key={i} className="border-b border-dashed"><td className="py-1.5">{n}</td><td className="py-1.5 text-right font-mono">{money(a)}</td></tr>
                            ))}
                            <tr className="font-bold"><td className="py-1.5">Total deductions</td><td className="py-1.5 text-right font-mono">{money(p.deductions_total)}</td></tr>
                        </tbody>
                    </table>
                </div>

                <div className="mt-6 flex items-center justify-between border-y-2 border-black py-3">
                    <div className="text-sm text-gray-600">Days — worked {p.days_worked} · absent {p.days_absent} · leave {p.days_leave}</div>
                    <div className="text-xl font-bold">NET PAY: {money(p.net_pay)}</div>
                </div>

                <div className="mt-10 grid grid-cols-2 gap-10 text-sm">
                    <div>
                        <div className="mt-8 border-t border-gray-400 pt-1">Employee signature</div>
                    </div>
                    <div>
                        <div className="mt-8 border-t border-gray-400 pt-1">Authorised by</div>
                    </div>
                </div>

                <PrintFootnote template={template} />
            </div>
        </div>
    );
}
