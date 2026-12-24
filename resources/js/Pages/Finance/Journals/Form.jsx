import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { ArrowLeft, CheckCircle2, Plus, Trash2 } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { Button } from '@/src/components/ui/buttons';
import { FormField } from '@/src/components/ui/forms';
import { Alert } from '@/src/components/ui/feedback';
import { formatCurrency } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const inputClass = 'h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm';

export default function JournalForm({ glAccounts, costCenters, defaultDate, currency }) {
    const [form, setForm] = useState({
        entry_date: defaultDate,
        memo: '',
        is_draft: false,
        lines: [
            { gl_account_id: '', cost_center_id: '', debit: '', credit: '', memo: '' },
            { gl_account_id: '', cost_center_id: '', debit: '', credit: '', memo: '' },
        ],
    });
    const [errors, setErrors] = useState({});
    const [saving, setSaving] = useState(false);

    const updateLine = (index, field, value) => {
        setForm((prev) => {
            const nextLines = [...prev.lines];
            const updated = { ...nextLines[index], [field]: value };
            // If user enters debit, clear credit on that line, and vice versa
            if (field === 'debit' && parseFloat(value) > 0) {
                updated.credit = '';
            } else if (field === 'credit' && parseFloat(value) > 0) {
                updated.debit = '';
            }
            nextLines[index] = updated;
            return { ...prev, lines: nextLines };
        });
    };

    const addLine = () => {
        setForm((prev) => ({
            ...prev,
            lines: [...prev.lines, { gl_account_id: '', cost_center_id: '', debit: '', credit: '', memo: '' }],
        }));
    };

    const removeLine = (index) => {
        if (form.lines.length <= 2) return;
        setForm((prev) => ({
            ...prev,
            lines: prev.lines.filter((_, i) => i !== index),
        }));
    };

    const totalDebit = form.lines.reduce((sum, l) => sum + (parseFloat(l.debit) || 0), 0);
    const totalCredit = form.lines.reduce((sum, l) => sum + (parseFloat(l.credit) || 0), 0);
    const difference = Math.abs(totalDebit - totalCredit);
    const isBalanced = difference < 0.005 && totalDebit > 0;

    const handleSubmit = (isDraft = false) => {
        setSaving(true);
        router.post(
            url('finance/journals'),
            { ...form, is_draft: isDraft },
            {
                preserveScroll: true,
                onError: (errs) => setErrors(errs),
                onFinish: () => setSaving(false),
            }
        );
    };

    return (
        <AppLayout
            title="New Journal Voucher"
            description="B12.1 — Record a manual double-entry General Ledger voucher (F-1, V-9)."
            breadcrumbs={[{ label: 'Finance' }, { label: 'Journal Entries', href: url('finance/journals') }, { label: 'New' }]}
            actions={
                <Button variant="outline" size="sm" asChild>
                    <Link href={url('finance/journals')}>
                        <ArrowLeft className="mr-1 h-4 w-4" /> Back to Register
                    </Link>
                </Button>
            }
        >
            <div className="space-y-6">
                <Section title="Voucher Header" description="Specify entry date, fiscal parameters, and overall purpose.">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <FormField label="Entry Date" required error={errors.entry_date}>
                            <input
                                type="date"
                                className={inputClass}
                                value={form.entry_date}
                                onChange={(e) => setForm((f) => ({ ...f, entry_date: e.target.value }))}
                            />
                        </FormField>
                        <FormField label="Voucher Memo / Description" required error={errors.memo}>
                            <input
                                className={inputClass}
                                placeholder="e.g. Monthly accruals, bank charge adjustment"
                                value={form.memo}
                                onChange={(e) => setForm((f) => ({ ...f, memo: e.target.value }))}
                            />
                        </FormField>
                    </div>
                </Section>

                <Section
                    title="Journal Lines"
                    description="Enter debit and credit legs. Debits and credits must balance exactly (V-9)."
                    actions={
                        <Button type="button" size="sm" variant="outline" onClick={addLine}>
                            <Plus className="mr-1 h-4 w-4" /> Add Line
                        </Button>
                    }
                >
                    {errors.lines && (
                        <Alert variant="destructive" className="mb-4">
                            {errors.lines}
                        </Alert>
                    )}

                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b text-left text-xs text-muted-foreground">
                                    <th className="py-2 pr-2">GL Account *</th>
                                    <th className="py-2 pr-2">Cost Center</th>
                                    <th className="py-2 pr-2">Line Memo</th>
                                    <th className="py-2 pr-2 text-right">Debit ({currency})</th>
                                    <th className="py-2 pr-2 text-right">Credit ({currency})</th>
                                    <th className="w-10 py-2"></th>
                                </tr>
                            </thead>
                            <tbody>
                                {form.lines.map((line, idx) => (
                                    <tr key={idx} className="border-b last:border-0">
                                        <td className="py-2 pr-2">
                                            <select
                                                className={inputClass}
                                                value={line.gl_account_id}
                                                onChange={(e) => updateLine(idx, 'gl_account_id', e.target.value)}
                                            >
                                                <option value="">Select Account…</option>
                                                {glAccounts.map((a) => (
                                                    <option key={a.id} value={a.id}>
                                                        {a.label}
                                                    </option>
                                                ))}
                                            </select>
                                        </td>
                                        <td className="py-2 pr-2">
                                            <select
                                                className={inputClass}
                                                value={line.cost_center_id}
                                                onChange={(e) => updateLine(idx, 'cost_center_id', e.target.value)}
                                            >
                                                <option value="">None</option>
                                                {costCenters.map((c) => (
                                                    <option key={c.id} value={c.id}>
                                                        {c.label}
                                                    </option>
                                                ))}
                                            </select>
                                        </td>
                                        <td className="py-2 pr-2">
                                            <input
                                                className={inputClass}
                                                placeholder="Optional line memo"
                                                value={line.memo}
                                                onChange={(e) => updateLine(idx, 'memo', e.target.value)}
                                            />
                                        </td>
                                        <td className="py-2 pr-2">
                                            <input
                                                type="number"
                                                step="0.01"
                                                min="0"
                                                className={`${inputClass} text-right font-mono`}
                                                placeholder="0.00"
                                                value={line.debit}
                                                onChange={(e) => updateLine(idx, 'debit', e.target.value)}
                                            />
                                        </td>
                                        <td className="py-2 pr-2">
                                            <input
                                                type="number"
                                                step="0.01"
                                                min="0"
                                                className={`${inputClass} text-right font-mono`}
                                                placeholder="0.00"
                                                value={line.credit}
                                                onChange={(e) => updateLine(idx, 'credit', e.target.value)}
                                            />
                                        </td>
                                        <td className="py-2 text-center">
                                            {form.lines.length > 2 && (
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="ghost"
                                                    onClick={() => removeLine(idx)}
                                                    className="text-muted-foreground hover:text-destructive"
                                                >
                                                    <Trash2 className="h-4 w-4" />
                                                </Button>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                            <tfoot>
                                <tr className="border-t font-semibold">
                                    <td colSpan={3} className="py-3 text-right">Totals:</td>
                                    <td className="py-3 pr-2 text-right font-mono text-base">
                                        {formatCurrency(totalDebit)}
                                    </td>
                                    <td className="py-3 pr-2 text-right font-mono text-base">
                                        {formatCurrency(totalCredit)}
                                    </td>
                                    <td></td>
                                </tr>
                                {!isBalanced && (
                                    <tr>
                                        <td colSpan={6} className="py-2 text-right text-xs text-destructive">
                                            Out of balance by {formatCurrency(difference)}. Debits must equal credits to post.
                                        </td>
                                    </tr>
                                )}
                            </tfoot>
                        </table>
                    </div>

                    <div className="mt-6 flex flex-wrap items-center justify-between gap-3 border-t pt-4">
                        <div className="flex items-center gap-2">
                            {isBalanced && (
                                <span className="flex items-center text-sm font-medium text-emerald-600">
                                    <CheckCircle2 className="mr-1.5 h-4 w-4" /> Balanced & ready
                                </span>
                            )}
                        </div>
                        <div className="flex items-center gap-2">
                            <Button
                                type="button"
                                variant="secondary"
                                onClick={() => handleSubmit(true)}
                                disabled={saving || !form.memo || form.lines.length < 2}
                            >
                                Save as Draft
                            </Button>
                            <Button
                                type="button"
                                onClick={() => handleSubmit(false)}
                                disabled={saving || !isBalanced || !form.memo}
                            >
                                Post Voucher
                            </Button>
                        </div>
                    </div>
                </Section>
            </div>
        </AppLayout>
    );
}
