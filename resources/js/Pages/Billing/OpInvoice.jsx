import { Link } from '@inertiajs/react';
import { ArrowLeft, Banknote, Printer, ReceiptText, Wallet } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { StatCard } from '@/src/components/data-display/stat-card';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { PrintFootnote, PrintLetterhead } from '@/src/components/printing/print-furniture';
import { formatCurrency } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const statusVariant = { unpaid: 'warning', part_paid: 'info', paid: 'success' };

/** B9.1 — the consolidated OP invoice: every live bill for the
 *  patient folded into one document, grouped by charge source
 *  (consultation → labs → imaging → pharmacy → other). Each line
 *  keeps its source invoice number + status; cancelled bills are
 *  already out. Payment status reads per line and in the totals. */
export default function OpInvoice({ patient, sections, totals, template }) {
    const overall = totals.due <= 0 ? 'paid'
        : (totals.paid > 0 ? 'part_paid' : 'unpaid');

    return (
        <AppLayout
            title={`OP invoice — ${patient.name}`}
            description="Every live bill for this patient as one consolidated invoice."
            breadcrumbs={[
                { label: 'Billing' },
                { label: 'OP Invoices', href: url('billing/op-invoice') },
                { label: patient.mrn ?? patient.name },
            ]}
        >
            <div className="mb-4 flex items-center justify-between print:hidden">
                <Button variant="ghost" size="sm" asChild>
                    <Link href={url('billing/op-invoice')}>
                        <ArrowLeft className="h-4 w-4" /> All OP invoices
                    </Link>
                </Button>
                <Button onClick={() => window.print()}>
                    <Printer className="h-4 w-4" /> Print
                </Button>
            </div>

            <div className="mb-4 grid grid-cols-2 gap-4 lg:grid-cols-4 print:hidden">
                <StatCard title="Total billed" value={<MoneyDisplay amount={totals.billed} />} icon={ReceiptText} />
                <StatCard title="Paid" value={<MoneyDisplay amount={totals.paid} />} icon={Banknote} />
                <StatCard title="Balance due" value={<MoneyDisplay amount={totals.due} />} icon={Wallet} />
                <StatCard title="Bills" value={totals.invoices} icon={ReceiptText} />
            </div>

            <div className="rounded-lg border bg-white shadow-sm print:block print:border-0 print:shadow-none">
                <div className="px-6 pt-6">
                    <PrintLetterhead template={template} />
                </div>
                <div className="flex flex-wrap items-start justify-between gap-3 border-b p-6">
                    <div>
                        <div className="text-lg font-bold tracking-wide">OUTPATIENT INVOICE</div>
                        <div className="mt-1 text-sm font-medium">{patient.name}</div>
                        <div className="text-xs text-muted-foreground">
                            {patient.mrn}
                            {patient.gender ? ` · ${patient.gender}` : ''}
                            {patient.age ? ` · ${patient.age}` : ''}
                            {patient.phone ? ` · ${patient.phone}` : ''}
                            {patient.category ? ` · ${patient.category}` : ''}
                        </div>
                    </div>
                    <Badge variant={statusVariant[overall]} className="text-xs">
                        {overall.replace('_', ' ')}
                    </Badge>
                </div>

                {sections.length === 0 ? (
                    <p className="p-6 text-sm text-muted-foreground">
                        No live bills for this patient — cancelled and voided documents never appear here.
                    </p>
                ) : sections.map((s) => (
                    <div key={s.key} className="border-b last:border-b-0">
                        <div className="bg-muted/40 px-6 py-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            {s.label}
                        </div>
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b text-left text-xs text-muted-foreground">
                                    <th className="px-6 py-1.5 w-20">Date</th>
                                    <th className="px-2 py-1.5">Item</th>
                                    <th className="px-2 py-1.5 w-28">Invoice</th>
                                    <th className="px-2 py-1.5 w-12 text-right">Qty</th>
                                    <th className="px-2 py-1.5 w-24 text-right">Unit</th>
                                    <th className="px-2 py-1.5 w-24 text-right">Amount</th>
                                    <th className="px-6 py-1.5 w-24 text-right">Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                {s.lines.map((l) => (
                                    <tr key={l.id} className="border-b last:border-b-0">
                                        <td className="px-6 py-1.5 text-xs text-muted-foreground">{l.date}</td>
                                        <td className="px-2 py-1.5">
                                            {l.description}
                                            {l.unresolved &&
                                                <Badge variant="warning" className="ml-1.5 px-1 text-[9px]">unpriced</Badge>}
                                        </td>
                                        <td className="px-2 py-1.5">
                                            <Link href={url(`billing/invoices/${l.invoice_id}`)}
                                                className="font-mono text-xs text-primary hover:underline print:text-foreground print:no-underline">
                                                {l.invoice}
                                            </Link>
                                        </td>
                                        <td className="px-2 py-1.5 text-right tabular-nums">{l.qty}</td>
                                        <td className="px-2 py-1.5 text-right tabular-nums">{formatCurrency(l.unit)}</td>
                                        <td className="px-2 py-1.5 text-right tabular-nums font-medium">
                                            {formatCurrency(l.total)}
                                        </td>
                                        <td className="px-6 py-1.5 text-right">
                                            <Badge variant={statusVariant[l.status] ?? 'outline'} className="text-[10px]">
                                                {l.status.replace('_', ' ')}
                                            </Badge>
                                        </td>
                                    </tr>
                                ))}
                                <tr className="bg-muted/20">
                                    <td colSpan={5} className="px-6 py-1.5 text-right text-xs font-semibold text-muted-foreground">
                                        {s.label} subtotal
                                    </td>
                                    <td className="px-2 py-1.5 text-right tabular-nums font-bold">
                                        {formatCurrency(s.billed)}
                                    </td>
                                    <td className="px-6 py-1.5 text-right text-[10px] text-muted-foreground">
                                        paid {formatCurrency(s.paid)}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                ))}

                {sections.length > 0 && (
                    <div className="flex flex-col items-end gap-1 p-6">
                        <div className="flex items-baseline gap-6 text-sm">
                            <span className="text-muted-foreground">Total billed</span>
                            <span className="w-32 text-right tabular-nums"><MoneyDisplay amount={totals.billed} /></span>
                        </div>
                        <div className="flex items-baseline gap-6 text-sm">
                            <span className="text-muted-foreground">Paid</span>
                            <span className="w-32 text-right tabular-nums"><MoneyDisplay amount={totals.paid} /></span>
                        </div>
                        <div className="mt-1 flex items-baseline gap-6 border-t pt-2">
                            <span className="font-semibold">Balance due</span>
                            <span className="w-32 text-right text-lg font-bold tabular-nums">
                                <MoneyDisplay amount={totals.due} />
                            </span>
                        </div>
                    </div>
                )}

                <div className="px-6 pb-6">
                    <PrintFootnote template={template} />
                </div>
            </div>
        </AppLayout>
    );
}
