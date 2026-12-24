import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { ArrowLeft, Save } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { Button } from '@/src/components/ui/buttons';
import { FormField } from '@/src/components/ui/forms';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { DatePicker, Input } from '@/src/components/ui/inputs';
import { url } from '@/src/lib/url';

export default function ExpenseForm({ categories, bankAccounts, suppliers, methods, defaultDate, currency }) {
    const [form, setForm] = useState({
        expense_date: defaultDate,
        expense_category_id: '',
        payee: '',
        description: '',
        amount: '',
        method: 'cash',
        bank_account_id: '',
        supplier_id: '',
        reference: '',
    });
    const [errors, setErrors] = useState({});
    const [saving, setSaving] = useState(false);

    const requiresBank = ['bank', 'cheque'].includes(form.method);

    const handleSubmit = (e) => {
        e.preventDefault();
        setSaving(true);
        router.post(url('finance/expenses'), form, {
            preserveScroll: true,
            onError: (errs) => setErrors(errs),
            onFinish: () => setSaving(false),
        });
    };

    return (
        <AppLayout
            title="Record Expense Voucher"
            description="B12.4 — Disburse operational funds and auto-post double-entry GL leg (F-1)."
            breadcrumbs={[{ label: 'Finance' }, { label: 'Expenses', href: url('finance/expenses') }, { label: 'New' }]}
            actions={
                <Button variant="outline" size="sm" asChild>
                    <Link href={url('finance/expenses')}>
                        <ArrowLeft className="mr-1 h-4 w-4" /> Back to Register
                    </Link>
                </Button>
            }
        >
            <form onSubmit={handleSubmit} className="space-y-6">
                <Section title="Voucher Details" description="Core expense classification and disbursement details.">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <FormField label="Expense Date" required error={errors.expense_date}>
                            <DatePicker
                                value={form.expense_date}
                                onChange={(d) => setForm((f) => ({ ...f, expense_date: d }))}
                            />
                        </FormField>

                        <FormField label="Expense Category" required error={errors.expense_category_id}>
                            <SearchableSelect
                                value={form.expense_category_id}
                                onChange={(v) => setForm((f) => ({ ...f, expense_category_id: v }))}
                                placeholder="Select Category…"
                                options={categories.map((c) => ({ value: c.id, label: `${c.name} (${c.code})` }))}
                            />
                        </FormField>

                        <FormField label="Payee / Recipient" required error={errors.payee}>
                            <Input
                                placeholder="Person, store, or service vendor"
                                value={form.payee}
                                onChange={(e) => setForm((f) => ({ ...f, payee: e.target.value }))}
                            />
                        </FormField>

                        <FormField label={`Amount (${currency})`} required error={errors.amount}>
                            <Input
                                type="number"
                                step="0.01"
                                min="0.01"
                                className="font-mono"
                                placeholder="0.00"
                                value={form.amount}
                                onChange={(e) => setForm((f) => ({ ...f, amount: e.target.value }))}
                            />
                        </FormField>

                        <div className="sm:col-span-2">
                            <FormField label="Description / Purpose" required error={errors.description}>
                                <Input
                                    placeholder="Brief narrative of what was purchased or serviced"
                                    value={form.description}
                                    onChange={(e) => setForm((f) => ({ ...f, description: e.target.value }))}
                                />
                            </FormField>
                        </div>
                    </div>
                </Section>

                <Section title="Payment Method & Settlement" description="Source of funds or vendor credit arrangement.">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <FormField label="Payment Method" required error={errors.method}>
                            <SearchableSelect
                                value={form.method}
                                onChange={(v) => v !== '' && setForm((f) => ({ ...f, method: v }))}
                                options={[
                                    ['cash', 'Cash on Hand'],
                                    ['mobile', 'Mobile Money'],
                                    ['bank', 'Bank Transfer'],
                                    ['cheque', 'Cheque'],
                                    ['on_credit', 'On Credit (Accounts Payable)'],
                                ]}
                            />
                        </FormField>

                        {requiresBank && (
                            <FormField label="Bank Account" required error={errors.bank_account_id}>
                                <SearchableSelect
                                    value={form.bank_account_id}
                                    onChange={(v) => setForm((f) => ({ ...f, bank_account_id: v }))}
                                    placeholder="Select Bank Account…"
                                    options={bankAccounts.map((b) => ({ value: b.id, label: b.label }))}
                                />
                            </FormField>
                        )}

                        <FormField label="External Reference" error={errors.reference}>
                            <Input
                                placeholder="Cheque #, M-Pesa code, or receipt ref"
                                value={form.reference}
                                onChange={(e) => setForm((f) => ({ ...f, reference: e.target.value }))}
                            />
                        </FormField>

                        <FormField label="Linked Supplier (Optional)" error={errors.supplier_id}>
                            <SearchableSelect
                                value={form.supplier_id}
                                onChange={(v) => setForm((f) => ({ ...f, supplier_id: v }))}
                                placeholder="None / One-off vendor"
                                options={suppliers.map((s) => ({ value: s.id, label: s.name }))}
                            />
                        </FormField>
                    </div>

                    <div className="mt-6 flex justify-end border-t pt-4">
                        <Button type="submit" disabled={saving || !form.amount || !form.payee || !form.expense_category_id}>
                            <Save className="mr-1.5 h-4 w-4" /> Record & Post Expense
                        </Button>
                    </div>
                </Section>
            </form>
        </AppLayout>
    );
}
