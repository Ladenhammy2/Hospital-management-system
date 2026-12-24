import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { ArrowLeft, CheckCircle, RotateCcw, Undo2 } from 'lucide-react';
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

export default function JournalShow({ entry, lines, totals }) {
    const { can } = usePermissions();
    const [reversing, setReversing] = useState(false);
    const [reason, setReason] = useState('');
    const [error, setError] = useState('');
    const [processing, setProcessing] = useState(false);

    const handlePostDraft = () => {
        setProcessing(true);
        router.post(url(`finance/journals/${entry.id}/post`), {}, {
            onFinish: () => setProcessing(false),
        });
    };

    const handleReverse = (e) => {
        e.preventDefault();
        if (!reason.trim()) {
            setError('A reversal reason is required (F-1).');
            return;
        }
        setProcessing(true);
        router.post(
            url(`finance/journals/${entry.id}/reverse`),
            { reason },
            {
                preserveScroll: true,
                onError: (errs) => setError(errs.reason || 'Failed to reverse voucher.'),
                onSuccess: () => setReversing(false),
                onFinish: () => setProcessing(false),
            }
        );
    };

    const statusVariant = entry.status === 'posted' ? 'success' : entry.status === 'draft' ? 'secondary' : 'destructive';

    return (
        <AppLayout
            title={`Voucher ${entry.entry_number}`}
            description={`B12.1 — ${entry.memo} (${formatDate(entry.entry_date)})`}
            breadcrumbs={[
                { label: 'Finance' },
                { label: 'Journal Entries', href: url('finance/journals') },
                { label: entry.entry_number },
            ]}
            actions={
                <div className="flex items-center gap-2">
                    <Button variant="outline" size="sm" asChild>
                        <Link href={url('finance/journals')}>
                            <ArrowLeft className="mr-1 h-4 w-4" /> Register
                        </Link>
                    </Button>
                    {entry.status === 'draft' && can('B12.1.edit') && (
                        <Button size="sm" onClick={handlePostDraft} disabled={processing}>
                            <CheckCircle className="mr-1 h-4 w-4" /> Post Voucher
                        </Button>
                    )}
                    {entry.can_reverse && can('B12.1.void') && (
                        <Button
                            size="sm"
                            variant="destructive"
                            onClick={() => {
                                setReversing(true);
                                setReason('');
                                setError('');
                            }}
                        >
                            <RotateCcw className="mr-1 h-4 w-4" /> Reverse Voucher
                        </Button>
                    )}
                </div>
            }
        >
            {/* Reversal Banners */}
            {entry.reversed_by && (
                <Alert variant="warning" className="mb-6">
                    This voucher has been reversed by{' '}
                    <Link
                        href={url(`finance/journals/${entry.reversed_by.id}`)}
                        className="font-mono font-medium underline"
                    >
                        {entry.reversed_by.number}
                    </Link>. Its financial impact has been unwound.
                </Alert>
            )}

            {entry.reverses && (
                <Alert variant="secondary" className="mb-6">
                    This voucher is a direct reversal of{' '}
                    <Link
                        href={url(`finance/journals/${entry.reverses.id}`)}
                        className="font-mono font-medium underline"
                    >
                        {entry.reverses.number}
                    </Link>.
                </Alert>
            )}

            <div className="grid gap-6 md:grid-cols-3">
                <div className="space-y-6 md:col-span-2">
                    <Section title="Voucher Legs" description="Double-entry debit and credit allocations.">
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="border-b text-left text-xs text-muted-foreground">
                                        <th className="py-2.5">Account</th>
                                        <th className="py-2.5">Cost Center</th>
                                        <th className="py-2.5">Line Memo</th>
                                        <th className="py-2.5 text-right">Debit</th>
                                        <th className="py-2.5 text-right">Credit</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {lines.map((l) => (
                                        <tr key={l.id} className="border-b last:border-0">
                                            <td className="py-2.5">
                                                <div className="font-mono text-xs font-semibold text-primary">
                                                    {l.account_code}
                                                </div>
                                                <div className="font-medium text-foreground">{l.account_name}</div>
                                                <div className="text-xs text-muted-foreground">{l.account_type}</div>
                                            </td>
                                            <td className="py-2.5 text-muted-foreground">
                                                {l.cost_center ?? '—'}
                                            </td>
                                            <td className="py-2.5 text-muted-foreground">
                                                {l.memo ?? '—'}
                                            </td>
                                            <td className="py-2.5 text-right font-mono">
                                                {l.debit > 0 ? <MoneyDisplay amount={l.debit} /> : '—'}
                                            </td>
                                            <td className="py-2.5 text-right font-mono">
                                                {l.credit > 0 ? <MoneyDisplay amount={l.credit} /> : '—'}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                                <tfoot>
                                    <tr className="border-t font-semibold">
                                        <td colSpan={3} className="py-3 text-right">Total:</td>
                                        <td className="py-3 text-right font-mono text-base">
                                            <MoneyDisplay amount={totals.debit} />
                                        </td>
                                        <td className="py-3 text-right font-mono text-base">
                                            <MoneyDisplay amount={totals.credit} />
                                        </td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </Section>
                </div>

                <div className="space-y-6">
                    <Section title="Voucher Details">
                        <dl className="space-y-3 text-sm">
                            <div className="flex justify-between border-b pb-2">
                                <dt className="text-muted-foreground">Status</dt>
                                <dd><Badge variant={statusVariant}>{entry.status}</Badge></dd>
                            </div>
                            <div className="flex justify-between border-b pb-2">
                                <dt className="text-muted-foreground">Entry Date</dt>
                                <dd className="font-medium">{formatDate(entry.entry_date)}</dd>
                            </div>
                            <div className="flex justify-between border-b pb-2">
                                <dt className="text-muted-foreground">Fiscal Period</dt>
                                <dd className="font-medium">{entry.fiscal_period ?? '—'}</dd>
                            </div>
                            <div className="flex justify-between border-b pb-2">
                                <dt className="text-muted-foreground">Currency</dt>
                                <dd className="font-medium">{entry.currency}</dd>
                            </div>
                            {entry.source_type && (
                                <div className="flex justify-between border-b pb-2">
                                    <dt className="text-muted-foreground">Originating Source</dt>
                                    <dd className="font-mono text-xs">{entry.source_type} #{entry.source_id}</dd>
                                </div>
                            )}
                            <div className="flex justify-between border-b pb-2">
                                <dt className="text-muted-foreground">Created By</dt>
                                <dd>{entry.created_by ?? '—'}</dd>
                            </div>
                            {entry.posted_by && (
                                <div className="flex justify-between border-b pb-2">
                                    <dt className="text-muted-foreground">Posted By</dt>
                                    <dd>{entry.posted_by} ({formatDateTime(entry.posted_at)})</dd>
                                </div>
                            )}
                        </dl>
                    </Section>
                </div>
            </div>

            {/* Reverse Dialog */}
            <Dialog open={reversing} onOpenChange={setReversing}>
                <DialogContent>
                    <form onSubmit={handleReverse}>
                        <DialogHeader>
                            <DialogTitle>Reverse Voucher {entry.entry_number}</DialogTitle>
                            <DialogDescription>
                                In accordance with financial ledger rules (F-1), posted entries are never modified or deleted.
                                Reversing will post an offsetting voucher that mirrors all debits and credits.
                            </DialogDescription>
                        </DialogHeader>
                        <div className="py-4">
                            <FormField label="Mandatory Reversal Reason" required error={error}>
                                <textarea
                                    className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm"
                                    rows={3}
                                    placeholder="Explain why this journal voucher is being reversed…"
                                    value={reason}
                                    onChange={(e) => setReason(e.target.value)}
                                />
                            </FormField>
                        </div>
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setReversing(false)}>
                                Cancel
                            </Button>
                            <Button type="submit" variant="destructive" disabled={processing || !reason.trim()}>
                                Confirm Reversal
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
