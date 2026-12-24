import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { ArrowLeft, Ban, Printer, RotateCcw } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import {
    Dialog, DialogContent, DialogDescription, DialogFooter,
    DialogHeader, DialogTitle,
} from '@/src/components/ui/dialogs';
import { FormField } from '@/src/components/ui/forms';
import { Alert } from '@/src/components/ui/feedback';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDate, formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

export default function ExpenseShow({ expense, currency }) {
    const { can } = usePermissions();
    const [voiding, setVoiding] = useState(false);
    const [reason, setReason] = useState('');
    const [error, setError] = useState('');
    const [processing, setProcessing] = useState(false);

    const handleVoid = (e) => {
        e.preventDefault();
        if (!reason.trim()) {
            setError('A void reason is required (F-1).');
            return;
        }
        setProcessing(true);
        router.post(
            url(`finance/expenses/${expense.id}/void`),
            { reason },
            {
                preserveScroll: true,
                onError: (errs) => setError(errs.reason || 'Failed to void expense.'),
                onSuccess: () => setVoiding(false),
                onFinish: () => setProcessing(false),
            }
        );
    };

    const isVoided = expense.status === 'voided';

    return (
        <AppLayout
            title={`Expense ${expense.expense_number}`}
            description={`B12.4 — ${expense.payee} (${formatDate(expense.expense_date)})`}
            breadcrumbs={[
                { label: 'Finance' },
                { label: 'Expenses', href: url('finance/expenses') },
                { label: expense.expense_number },
            ]}
            actions={
                <div className="flex items-center gap-2">
                    <Button variant="outline" size="sm" asChild>
                        <Link href={url('finance/expenses')}>
                            <ArrowLeft className="mr-1 h-4 w-4" /> Register
                        </Link>
                    </Button>
                    <Button variant="outline" size="sm" asChild>
                        <Link href={url(`finance/expenses/${expense.id}/print`)} target="_blank">
                            <Printer className="mr-1 h-4 w-4" /> Print Voucher
                        </Link>
                    </Button>
                    {!isVoided && can('B12.4.void') && (
                        <Button
                            size="sm"
                            variant="destructive"
                            onClick={() => {
                                setVoiding(true);
                                setReason('');
                                setError('');
                            }}
                        >
                            <Ban className="mr-1 h-4 w-4" /> Void Expense
                        </Button>
                    )}
                </div>
            }
        >
            {isVoided && (
                <Alert variant="destructive" className="mb-6">
                    <div>
                        <div className="font-semibold">This expense voucher has been voided.</div>
                        <div className="text-sm">
                            Reason: {expense.voided_reason} (Voided by {expense.voided_by} on{' '}
                            {formatDateTime(expense.voided_at)})
                        </div>
                    </div>
                </Alert>
            )}

            <div className="grid gap-6 md:grid-cols-3">
                <div className="space-y-6 md:col-span-2">
                    <Section title="Voucher Summary" description="Approved disbursement details.">
                        <div className="rounded-lg border bg-card p-5">
                            <div className="text-xs uppercase tracking-wider text-muted-foreground">Disbursed Amount</div>
                            <div className="mt-1 text-3xl font-bold tracking-tight text-foreground">
                                <MoneyDisplay amount={expense.amount} />
                            </div>
                            <div className="mt-4 grid gap-4 border-t pt-4 sm:grid-cols-2">
                                <div>
                                    <div className="text-xs text-muted-foreground">Payee / Beneficiary</div>
                                    <div className="text-base font-semibold">{expense.payee}</div>
                                </div>
                                <div>
                                    <div className="text-xs text-muted-foreground">Category</div>
                                    <div className="text-base font-semibold">{expense.category}</div>
                                </div>
                                <div className="sm:col-span-2">
                                    <div className="text-xs text-muted-foreground">Description</div>
                                    <div className="text-sm">{expense.description}</div>
                                </div>
                            </div>
                        </div>
                    </Section>

                    <Section title="Settlement & Accounting" description="Payment method and double-entry integration.">
                        <dl className="grid gap-4 sm:grid-cols-2 text-sm">
                            <div>
                                <dt className="text-muted-foreground">Payment Method</dt>
                                <dd className="font-medium capitalize">{expense.method.replace('_', ' ')}</dd>
                            </div>
                            {expense.bank_account && (
                                <div>
                                    <dt className="text-muted-foreground">Disbursing Bank</dt>
                                    <dd className="font-medium">{expense.bank_account}</dd>
                                </div>
                            )}
                            {expense.reference && (
                                <div>
                                    <dt className="text-muted-foreground">Transaction Reference</dt>
                                    <dd className="font-mono">{expense.reference}</dd>
                                </div>
                            )}
                            {expense.supplier && (
                                <div>
                                    <dt className="text-muted-foreground">Linked Supplier</dt>
                                    <dd className="font-medium">{expense.supplier}</dd>
                                </div>
                            )}
                            {expense.journal_number && (
                                <div>
                                    <dt className="text-muted-foreground">General Ledger Journal</dt>
                                    <dd>
                                        <Link
                                            href={url(`finance/journals/${expense.journal_id}`)}
                                            className="font-mono text-primary underline hover:text-primary/80"
                                        >
                                            {expense.journal_number}
                                        </Link>
                                    </dd>
                                </div>
                            )}
                        </dl>
                    </Section>
                </div>

                <div className="space-y-6">
                    <Section title="Audit Metadata">
                        <dl className="space-y-3 text-sm">
                            <div className="flex justify-between border-b pb-2">
                                <dt className="text-muted-foreground">Status</dt>
                                <dd>
                                    <Badge variant={isVoided ? 'destructive' : 'success'}>
                                        {expense.status}
                                    </Badge>
                                </dd>
                            </div>
                            <div className="flex justify-between border-b pb-2">
                                <dt className="text-muted-foreground">Voucher Date</dt>
                                <dd className="font-medium">{formatDate(expense.expense_date)}</dd>
                            </div>
                            <div className="flex justify-between border-b pb-2">
                                <dt className="text-muted-foreground">Recorded By</dt>
                                <dd>{expense.created_by ?? '—'}</dd>
                            </div>
                            <div className="flex justify-between border-b pb-2">
                                <dt className="text-muted-foreground">Recorded At</dt>
                                <dd>{formatDateTime(expense.created_at)}</dd>
                            </div>
                            <div className="flex justify-between border-b pb-2">
                                <dt className="text-muted-foreground">Print Count (F-9)</dt>
                                <dd className="font-mono">{expense.printed_count}</dd>
                            </div>
                        </dl>
                    </Section>
                </div>
            </div>

            {/* Void Expense Dialog */}
            <Dialog open={voiding} onOpenChange={setVoiding}>
                <DialogContent>
                    <form onSubmit={handleVoid}>
                        <DialogHeader>
                            <DialogTitle>Void Expense Voucher {expense.expense_number}</DialogTitle>
                            <DialogDescription>
                                Voiding will reverse this payment and its associated General Ledger journal voucher (F-1).
                                A mandatory reason must be provided.
                            </DialogDescription>
                        </DialogHeader>
                        <div className="py-4">
                            <FormField label="Mandatory Void Reason" required error={error}>
                                <textarea
                                    className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm"
                                    rows={3}
                                    placeholder="Explain why this expense is being voided…"
                                    value={reason}
                                    onChange={(e) => setReason(e.target.value)}
                                />
                            </FormField>
                        </div>
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setVoiding(false)}>
                                Cancel
                            </Button>
                            <Button type="submit" variant="destructive" disabled={processing || !reason.trim()}>
                                Confirm Void
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
