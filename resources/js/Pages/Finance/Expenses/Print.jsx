import { useEffect } from 'react';
import { Head } from '@inertiajs/react';
import { PrintFootnote, PrintLetterhead } from '@/src/components/printing/print-furniture';
import { formatCurrency, formatDate } from '@/src/lib/formatters';

export default function ExpensePrint({ expense, currency, template }) {
    useEffect(() => {
        window.print();
    }, []);

    return (
        <div className="min-h-screen bg-white p-8 text-black print:p-0">
            <Head title={`Payment Voucher - ${expense.expense_number}`} />

            <div className="mx-auto max-w-3xl rounded-lg border p-8 print:border-none print:p-0">
                <PrintLetterhead template={template} />

                {/* Header */}
                <div className="flex items-start justify-between border-b pb-4">
                    <div>
                        <h1 className="text-2xl font-bold uppercase tracking-wider">Payment Voucher</h1>
                        <div className="text-sm text-gray-600">Disbursement / Petty Cash Order</div>
                    </div>
                    <div className="text-right">
                        <div className="font-mono text-lg font-bold">{expense.expense_number}</div>
                        <div className="text-sm">Date: {formatDate(expense.expense_date)}</div>
                        {expense.is_copy && (
                            <div className="mt-1 inline-block rounded border border-red-600 px-2 py-0.5 text-xs font-bold uppercase text-red-600">
                                COPY / DUPLICATE (Print #{expense.printed_count})
                            </div>
                        )}
                    </div>
                </div>

                {/* Details Table */}
                <div className="my-6 space-y-4 text-sm">
                    <div className="grid grid-cols-2 gap-4 border-b pb-4">
                        <div>
                            <div className="text-xs uppercase text-gray-500">Paid To (Beneficiary):</div>
                            <div className="text-base font-bold">{expense.payee}</div>
                        </div>
                        <div>
                            <div className="text-xs uppercase text-gray-500">Expense Category:</div>
                            <div className="text-base font-semibold">{expense.category}</div>
                        </div>
                    </div>

                    <div className="border-b pb-4">
                        <div className="text-xs uppercase text-gray-500">Description / Purpose of Payment:</div>
                        <div className="mt-1 text-base">{expense.description}</div>
                    </div>

                    <div className="grid grid-cols-3 gap-4 border-b pb-4">
                        <div>
                            <div className="text-xs uppercase text-gray-500">Payment Mode:</div>
                            <div className="font-semibold capitalize">{expense.method.replace('_', ' ')}</div>
                        </div>
                        {expense.bank_account && (
                            <div>
                                <div className="text-xs uppercase text-gray-500">Bank Account:</div>
                                <div className="font-semibold">{expense.bank_account}</div>
                            </div>
                        )}
                        {expense.reference && (
                            <div>
                                <div className="text-xs uppercase text-gray-500">Reference / Cheque #:</div>
                                <div className="font-mono font-semibold">{expense.reference}</div>
                            </div>
                        )}
                        {expense.supplier && (
                            <div>
                                <div className="text-xs uppercase text-gray-500">Supplier:</div>
                                <div className="font-semibold">{expense.supplier}</div>
                            </div>
                        )}
                        {expense.journal_number && (
                            <div>
                                <div className="text-xs uppercase text-gray-500">GL Journal Entry:</div>
                                <div className="font-mono font-semibold">{expense.journal_number}</div>
                            </div>
                        )}
                    </div>

                    {/* Amount Banner */}
                    <div className="my-6 rounded bg-gray-100 p-4 print:bg-gray-50">
                        <div className="flex items-center justify-between">
                            <div className="text-base font-bold uppercase">Total Amount Paid:</div>
                            <div className="font-mono text-2xl font-bold">
                                {formatCurrency(expense.amount)}
                            </div>
                        </div>
                    </div>
                </div>

                {/* Signatures */}
                <div className="mt-16 grid grid-cols-4 gap-4 text-center text-xs">
                    <div className="border-t pt-2">
                        <div className="font-semibold">{expense.created_by ?? 'Preparer'}</div>
                        <div className="text-gray-500">Prepared By</div>
                    </div>
                    <div className="border-t pt-2">
                        <div className="h-4"></div>
                        <div className="text-gray-500">Checked / Verified By</div>
                    </div>
                    <div className="border-t pt-2">
                        <div className="h-4"></div>
                        <div className="text-gray-500">Approved By</div>
                    </div>
                    <div className="border-t pt-2">
                        <div className="h-4"></div>
                        <div className="text-gray-500">Received By (Signature)</div>
                    </div>
                </div>

                <PrintFootnote template={template} />
            </div>
        </div>
    );
}
