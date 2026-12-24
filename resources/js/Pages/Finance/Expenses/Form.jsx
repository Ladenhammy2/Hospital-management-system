import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { ArrowLeft, Save } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { Button } from '@/src/components/ui/buttons';
import { FormField } from '@/src/components/ui/forms';
import { url } from '@/src/lib/url';

const inputClass = 'h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm';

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
                            <input
                                type="date"
                                className={inputClass}
                                value={form.expense_date}
                                onChange={(e) => setForm((f) => ({ ...f, expense_date: e.target.value }))}
                            />
                        </FormField>

                        <FormField label="Expense Category" required error={errors.expense_category_id}>
                            <select
                                className={inputClass}
                                value={form.expense_category_id}
                                onChange={(e) => setForm((f) => ({ ...f, expense_category_id: e.target.value }))}
                            >
                                <option value="">Select Category…</option>
                                {categories.map((c) => (
                                    <option key={c.id} value={c.id}>
                                        {c.name} ({c.code})
                                    </option>
                                ))}
                            </select>
                        </FormField>

                        <FormField label="Payee / Recipient" required error={errors.payee}>
                            <input
                                className={inputClass}
                                placeholder="Person, store, or service vendor"
                                value={form.payee}
                                onChange={(e) => setForm((f) => ({ ...f, payee: e.target.value }))}
                            />
                        </FormField>

                        <FormField label={`Amount (${currency})`} required error={errors.amount}>
                            <input
                                type="number"
                                step="0.01"
                                min="0.01"
                                className={`${inputClass} font-mono`}
                                placeholder="0.00"
                                value={form.amount}
                                onChange={(e) => setForm((f) => ({ ...f, amount: e.target.value }))}
                            />
                        </FormField>

                        <div className="sm:col-span-2">
                            <FormField label="Description / Purpose" required error={errors.description}>
                                <input
                                    className={inputClass}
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
                            <select
                                className={inputClass}
                                value={form.method}
                                onChange={(e) => setForm((f) => ({ ...f, method: e.target.value }))}
                            >
                                <option value="cash">Cash on Hand</option>
                                <option value="mobile">Mobile Money</option>
                                <option value="bank">Bank Transfer</option>
                                <option value="cheque">Cheque</option>
                                <option value="on_credit">On Credit (Accounts Payable)</option>
                            </select>
                        </FormField>

                        {requiresBank && (
                            <FormField label="Bank Account" required error={errors.bank_account_id}>
                                <select
                                    className={inputClass}
                                    value={form.bank_account_id}
                                    onChange={(e) => setForm((f) => ({ ...f, bank_account_id: e.target.value }))}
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

                        <FormField label="External Reference" error={errors.reference}>
                            <input
                                className={inputClass}
                                placeholder="Cheque #, M-Pesa code, or receipt ref"
                                value={form.reference}
                                onChange={(e) => setForm((f) => ({ ...f, reference: e.target.value }))}
                            />
                        </FormField>

                        <FormField label="Linked Supplier (Optional)" error={errors.supplier_id}>
                            <select
                                className={inputClass}
                                value={form.supplier_id}
                                onChange={(e) => setForm((f) => ({ ...f, supplier_id: e.target.value }))}
                            >
                                <option value="">None / One-off vendor</option>
                                {suppliers.map((s) => (
                                    <option key={s.id} value={s.id}>
                                        {s.name}
                                    </option>
                                ))}
                            </select>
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
