import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { CreditCard, Download, Filter, HandCoins, RotateCcw } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { DataTable } from '@/src/components/data-display/data-table';
import { EmptyState } from '@/src/components/ui/feedback';
import {
    Dialog, DialogContent, DialogDescription, DialogFooter,
    DialogHeader, DialogTitle,
} from '@/src/components/ui/dialogs';
import { FormField } from '@/src/components/ui/forms';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatCurrency, formatDate, formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const inputClass = 'h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm';

export default function SupplierPaymentsIndex({ payments, openInvoices, bankAccounts, methods, referenceRequired, filters, stats }) {
    const { can } = usePermissions();

    // Paying state
    const [payingInvoice, setPayingInvoice] = useState(null);
    const [payForm, setPayForm] = useState({
        supplier_invoice_id: '',
        amount: '',
        method: 'bank',
        bank_account_id: '',
        reference: '',
    });
    const [payErrors, setPayErrors] = useState({});
    const [paying, setPaying] = useState(false);

    // Reversing state
    const [reversingPayment, setReversingPayment] = useState(null);
    const [reverseReason, setReverseReason] = useState('');
    const [reverseError, setReverseError] = useState('');
    const [reversing, setReversing] = useState(false);

    // Filter form state
    const [filterForm, setFilterForm] = useState({
        from: filters.from ?? '',
        to: filters.to ?? '',
        status: filters.status ?? '',
    });

    const openPayDialog = (inv) => {
        setPayingInvoice(inv);
        setPayForm({
            supplier_invoice_id: inv.id,
            amount: inv.balance_due,
            method: 'bank',
            bank_account_id: bankAccounts[0]?.id ?? '',
            reference: '',
        });
        setPayErrors({});
    };

    const submitPayment = (e) => {
        e.preventDefault();
        setPaying(true);
        router.post(url('finance/supplier-payments'), payForm, {
            preserveScroll: true,
            onError: (errs) => setPayErrors(errs),
            onSuccess: () => setPayingInvoice(null),
            onFinish: () => setPaying(false),
        });
    };

    const submitReversal = (e) => {
        e.preventDefault();
        if (!reverseReason.trim()) {
            setReverseError('A reversal reason is required (F-1).');
            return;
        }
        setReversing(true);
        router.post(
            url(`finance/supplier-payments/${reversingPayment.id}/reverse`),
            { reason: reverseReason },
            {
                preserveScroll: true,
                onError: (errs) => setReverseError(errs.reason || 'Failed to reverse payment.'),
                onSuccess: () => setReversingPayment(null),
                onFinish: () => setReversing(false),
            }
        );
    };

    const applyFilters = (e) => {
        e.preventDefault();
        router.get(url('finance/supplier-payments'), filterForm, { preserveState: true });
    };

    const paymentColumns = [
        {
            accessorKey: 'payment_number',
            header: 'Payment #',
            cell: ({ getValue }) => <span className="font-mono font-medium text-foreground">{getValue()}</span>,
        },
        {
            accessorKey: 'invoice_number',
            header: 'Invoice #',
            cell: ({ row }) => (
                <Link
                    href={url(`procurement/invoices/${row.original.invoice_id}`)}
                    className="font-mono text-primary hover:underline"
                >
                    {row.original.invoice_number}
                </Link>
            ),
        },
        {
            accessorKey: 'supplier_name',
            header: 'Supplier',
            cell: ({ getValue }) => <span className="font-medium">{getValue()}</span>,
        },
        {
            accessorKey: 'amount',
            header: 'Amount',
            cell: ({ getValue }) => <MoneyDisplay amount={getValue()} />,
        },
        {
            accessorKey: 'method',
            header: 'Method',
            cell: ({ row }) => (
                <div>
                    <span className="capitalize">{row.original.method}</span>
                    {row.original.bank_account && (
                        <div className="text-xs text-muted-foreground">{row.original.bank_account}</div>
                    )}
                </div>
            ),
        },
        {
            accessorKey: 'reference',
            header: 'Reference',
            cell: ({ getValue }) => getValue() ? <span className="font-mono text-xs">{getValue()}</span> : '—',
        },
        {
            accessorKey: 'status',
            header: 'Status',
            cell: ({ getValue }) => {
                const s = getValue();
                return <Badge variant={s === 'posted' ? 'success' : 'destructive'}>{s}</Badge>;
            },
        },
        {
            accessorKey: 'paid_at',
            header: 'Paid Date',
            cell: ({ getValue }) => formatDate(getValue()),
        },
        {
            accessorKey: 'paid_by',
            header: 'Paid By',
            cell: ({ getValue }) => getValue() ?? '—',
        },
        {
            id: 'actions',
            header: '',
            cell: ({ row }) =>
                row.original.status === 'posted' && can('B12.3.void') && (
                    <Button
                        size="sm"
                        variant="ghost"
                        onClick={() => {
                            setReversingPayment(row.original);
                            setReverseReason('');
                            setReverseError('');
                        }}
                        title="Reverse Payment"
                    >
                        <RotateCcw className="h-4 w-4 text-destructive" />
                    </Button>
                ),
        },
    ];

    const openInvoiceColumns = [
        {
            accessorKey: 'number',
            header: 'Invoice #',
            cell: ({ row }) => (
                <Link
                    href={url(`procurement/invoices/${row.original.id}`)}
                    className="font-mono font-medium text-primary hover:underline"
                >
                    {row.original.number}
                </Link>
            ),
        },
        {
            accessorKey: 'supplier_name',
            header: 'Supplier',
            cell: ({ getValue }) => <span className="font-medium">{getValue()}</span>,
        },
        {
            accessorKey: 'invoice_date',
            header: 'Invoice Date',
            cell: ({ getValue }) => formatDate(getValue()),
        },
        {
            accessorKey: 'invoice_total',
            header: 'Total',
            cell: ({ getValue }) => <MoneyDisplay amount={getValue()} />,
        },
        {
            accessorKey: 'balance_due',
            header: 'Balance Due',
            cell: ({ getValue }) => <span className="font-semibold text-destructive"><MoneyDisplay amount={getValue()} /></span>,
        },
        {
            id: 'actions',
            header: '',
            cell: ({ row }) =>
                can('B12.3.create') && (
                    <Button size="sm" onClick={() => openPayDialog(row.original)}>
                        <HandCoins className="mr-1.5 h-3.5 w-3.5" /> Disburse
                    </Button>
                ),
        },
    ];

    return (
        <AppLayout
            title="Supplier Payments"
            description="B12.3 — Accounts Payable disbursements, supplier invoice settlements, and bank integrations."
            breadcrumbs={[{ label: 'Finance' }, { label: 'Supplier Payments' }]}
            actions={
                can('B12.3.export') && (
                    <Button
                        variant="outline"
                        size="sm"
                        onClick={() => {
                            const params = new URLSearchParams(filterForm).toString();
                            window.location.href = url(`finance/supplier-payments-export?${params}`);
                        }}
                    >
                        <Download className="mr-1 h-4 w-4" /> Export CSV
                    </Button>
                )
            }
        >
            <div className="mb-6 grid gap-4 sm:grid-cols-3">
                <StatCard title="Total Disbursed" value={<MoneyDisplay amount={stats.total_paid} />} />
                <StatCard title="Outstanding Accounts Payable" value={<MoneyDisplay amount={stats.open_ap_total} />} />
                <StatCard title="Open Payable Invoices" value={stats.open_invoices_count} />
            </div>

            {/* Open AP Invoices */}
            <Section
                title="Accounts Payable Worklist"
                description="Matched supplier invoices awaiting full or partial disbursement."
                className="mb-8"
            >
                {openInvoices.length === 0 ? (
                    <div className="rounded-md border border-dashed p-6 text-center text-sm text-muted-foreground">
                        All matched supplier invoices are fully settled.
                    </div>
                ) : (
                    <DataTable
                        columns={openInvoiceColumns}
                        data={openInvoices}
                        globalFilterPlaceholder="Search open payables by supplier or invoice #…"
                    />
                )}
            </Section>

            {/* Payment History Register */}
            <Section title="Supplier Disbursements Register" description="Audit log of all processed supplier payments.">
                <form onSubmit={applyFilters} className="mb-4 flex flex-wrap items-center gap-3">
                    <input
                        type="date"
                        className="h-9 rounded-md border border-input bg-white px-3 text-sm"
                        value={filterForm.from}
                        onChange={(e) => setFilterForm((f) => ({ ...f, from: e.target.value }))}
                        title="From Date"
                    />
                    <span className="text-muted-foreground">to</span>
                    <input
                        type="date"
                        className="h-9 rounded-md border border-input bg-white px-3 text-sm"
                        value={filterForm.to}
                        onChange={(e) => setFilterForm((f) => ({ ...f, to: e.target.value }))}
                        title="To Date"
                    />
                    <select
                        className="h-9 rounded-md border border-input bg-white px-3 text-sm"
                        value={filterForm.status}
                        onChange={(e) => setFilterForm((f) => ({ ...f, status: e.target.value }))}
                    >
                        <option value="">All Statuses</option>
                        <option value="posted">Posted</option>
                        <option value="reversed">Reversed</option>
                    </select>
                    <Button type="submit" size="sm" variant="outline">
                        <Filter className="mr-1 h-3.5 w-3.5" /> Filter
                    </Button>
                </form>

                {payments.data?.length === 0 ? (
                    <EmptyState
                        icon={CreditCard}
                        title="No supplier payments recorded"
                        description="Payments made against supplier invoices will be listed here."
                    />
                ) : (
                    <DataTable
                        columns={paymentColumns}
                        data={payments.data ?? []}
                        globalFilterPlaceholder="Search payments…"
                    />
                )}
            </Section>

            {/* Pay Dialog */}
            <Dialog open={Boolean(payingInvoice)} onOpenChange={(open) => !open && setPayingInvoice(null)}>
                <DialogContent>
                    <form onSubmit={submitPayment}>
                        <DialogHeader>
                            <DialogTitle>Disburse Payment to {payingInvoice?.supplier_name}</DialogTitle>
                            <DialogDescription>
                                Invoice {payingInvoice?.number} · Balance Due: {formatCurrency(payingInvoice?.balance_due ?? 0)}
                            </DialogDescription>
                        </DialogHeader>
                        <div className="space-y-4 py-4">
                            <FormField label="Amount to Disburse" required error={payErrors.amount}>
                                <input
                                    type="number"
                                    step="0.01"
                                    min="0.01"
                                    max={payingInvoice?.balance_due}
                                    className={`${inputClass} font-mono`}
                                    value={payForm.amount}
                                    onChange={(e) => setPayForm((f) => ({ ...f, amount: e.target.value }))}
                                />
                            </FormField>

                            <FormField label="Payment Method" required error={payErrors.method}>
                                <select
                                    className={inputClass}
                                    value={payForm.method}
                                    onChange={(e) => setPayForm((f) => ({ ...f, method: e.target.value }))}
                                >
                                    <option value="bank">Bank Transfer</option>
                                    <option value="cheque">Cheque</option>
                                    <option value="mobile">Mobile Money</option>
                                    <option value="cash">Cash on Hand</option>
                                </select>
                            </FormField>

                            {['bank', 'cheque'].includes(payForm.method) && (
                                <FormField label="Disbursing Bank Account" required error={payErrors.bank_account_id}>
                                    <select
                                        className={inputClass}
                                        value={payForm.bank_account_id}
                                        onChange={(e) => setPayForm((f) => ({ ...f, bank_account_id: e.target.value }))}
                                    >
                                        <option value="">Select Bank Account…</option>
                                        {bankAccounts.map((b) => (
                                            <option key={b.id} value={b.id}>
                                                {b.label}
                                            </option>
                                        ))}
                                    </select>
                                </FormField>
                            )}

                            <FormField
                                label="Payment Reference"
                                required={referenceRequired.includes(payForm.method)}
                                error={payErrors.reference}
                            >
                                <input
                                    className={inputClass}
                                    placeholder="Cheque #, EFT transaction code, or M-Pesa ref"
                                    value={payForm.reference}
                                    onChange={(e) => setPayForm((f) => ({ ...f, reference: e.target.value }))}
                                />
                            </FormField>
                        </div>
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setPayingInvoice(null)}>
                                Cancel
                            </Button>
                            <Button type="submit" disabled={paying || !payForm.amount}>
                                Confirm & Disburse
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Reverse Dialog */}
            <Dialog open={Boolean(reversingPayment)} onOpenChange={(open) => !open && setReversingPayment(null)}>
                <DialogContent>
                    <form onSubmit={submitReversal}>
                        <DialogHeader>
                            <DialogTitle>Reverse Payment {reversingPayment?.payment_number}</DialogTitle>
                            <DialogDescription>
                                Reversing this payment re-opens the invoice balance and reverses the associated General Ledger entry (F-1).
                                Second-user separation applies (Z-4).
                            </DialogDescription>
                        </DialogHeader>
                        <div className="py-4">
                            <FormField label="Mandatory Reversal Reason" required error={reverseError}>
                                <textarea
                                    className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm"
                                    rows={3}
                                    placeholder="State why this supplier disbursement is being reversed…"
                                    value={reverseReason}
                                    onChange={(e) => setReverseReason(e.target.value)}
                                />
                            </FormField>
                        </div>
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setReversingPayment(null)}>
                                Cancel
                            </Button>
                            <Button type="submit" variant="destructive" disabled={reversing || !reverseReason.trim()}>
                                Confirm Reversal
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
