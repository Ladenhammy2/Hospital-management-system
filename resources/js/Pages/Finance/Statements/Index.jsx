import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import {
    Banknote,
    BarChart3,
    BookOpen,
    CheckCircle2,
    Download,
    FileSpreadsheet,
    Filter,
    Layers,
    Network,
    Scale,
    TrendingDown,
    TrendingUp,
} from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatCurrency, formatDate } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const inputClass = 'h-9 rounded-md border border-input bg-white px-3 text-sm shadow-sm';

export default function StatementsIndex({ tab, filters, data, accounts }) {
    const { can } = usePermissions();

    const [filterForm, setFilterForm] = useState({
        tab: tab,
        from: filters.from ?? '',
        to: filters.to ?? '',
        account_id: filters.account_id ?? '',
    });

    const handleTabChange = (newTab) => {
        const next = { ...filterForm, tab: newTab };
        setFilterForm(next);
        router.get(url('finance/statements'), next, { preserveState: true });
    };

    const handleFilterSubmit = (e) => {
        e.preventDefault();
        router.get(url('finance/statements'), filterForm, { preserveState: true });
    };

    const drillAccount = (accountId) => {
        const next = { ...filterForm, tab: 'ledger', account_id: accountId };
        setFilterForm(next);
        router.get(url('finance/statements'), next, { preserveState: true });
    };

    const exportCsv = () => {
        const params = new URLSearchParams(filterForm).toString();
        window.location.href = url(`finance/statements-export?${params}`);
    };

    return (
        <AppLayout
            title="Trial Balance & Financial Statements"
            description="B12.5 — Full double-entry financial reporting: Trial Balance, Income Statement, Balance Sheet, and General Ledger drilldowns."
            breadcrumbs={[{ label: 'Finance' }, { label: 'Statements' }]}
            actions={
                can('B12.5.export') && (
                    <Button variant="outline" size="sm" onClick={exportCsv}>
                        <Download className="mr-1.5 h-4 w-4" /> Export Active CSV
                    </Button>
                )
            }
        >
            {/* Tab selection */}
            <div className="mb-6 flex flex-wrap border-b">
                <button
                    type="button"
                    onClick={() => handleTabChange('trial_balance')}
                    className={`border-b-2 px-4 py-2.5 text-sm font-medium transition-colors ${
                        tab === 'trial_balance'
                            ? 'border-primary text-primary'
                            : 'border-transparent text-muted-foreground hover:text-foreground'
                    }`}
                >
                    <span className="flex items-center gap-1.5">
                        <Scale className="h-4 w-4" /> Trial Balance
                    </span>
                </button>
                <button
                    type="button"
                    onClick={() => handleTabChange('profit_loss')}
                    className={`border-b-2 px-4 py-2.5 text-sm font-medium transition-colors ${
                        tab === 'profit_loss'
                            ? 'border-primary text-primary'
                            : 'border-transparent text-muted-foreground hover:text-foreground'
                    }`}
                >
                    <span className="flex items-center gap-1.5">
                        <TrendingUp className="h-4 w-4" /> Income Statement (P&amp;L)
                    </span>
                </button>
                <button
                    type="button"
                    onClick={() => handleTabChange('balance_sheet')}
                    className={`border-b-2 px-4 py-2.5 text-sm font-medium transition-colors ${
                        tab === 'balance_sheet'
                            ? 'border-primary text-primary'
                            : 'border-transparent text-muted-foreground hover:text-foreground'
                    }`}
                >
                    <span className="flex items-center gap-1.5">
                        <Layers className="h-4 w-4" /> Balance Sheet
                    </span>
                </button>
                <button
                    type="button"
                    onClick={() => handleTabChange('cash_flow')}
                    className={`border-b-2 px-4 py-2.5 text-sm font-medium transition-colors ${
                        tab === 'cash_flow'
                            ? 'border-primary text-primary'
                            : 'border-transparent text-muted-foreground hover:text-foreground'
                    }`}
                >
                    <span className="flex items-center gap-1.5">
                        <Banknote className="h-4 w-4" /> Statement of Cash Flows
                    </span>
                </button>
                <button
                    type="button"
                    onClick={() => handleTabChange('cost_center')}
                    className={`border-b-2 px-4 py-2.5 text-sm font-medium transition-colors ${
                        tab === 'cost_center'
                            ? 'border-primary text-primary'
                            : 'border-transparent text-muted-foreground hover:text-foreground'
                    }`}
                >
                    <span className="flex items-center gap-1.5">
                        <Network className="h-4 w-4" /> Cost Center Performance
                    </span>
                </button>
                <button
                    type="button"
                    onClick={() => handleTabChange('ledger')}
                    className={`border-b-2 px-4 py-2.5 text-sm font-medium transition-colors ${
                        tab === 'ledger'
                            ? 'border-primary text-primary'
                            : 'border-transparent text-muted-foreground hover:text-foreground'
                    }`}
                >
                    <span className="flex items-center gap-1.5">
                        <BookOpen className="h-4 w-4" /> Account Ledger Drilldown
                    </span>
                </button>
            </div>

            {/* Filter Bar */}
            <Section title="Reporting Parameters" className="mb-6">
                <form onSubmit={handleFilterSubmit} className="flex flex-wrap items-center gap-3">
                    <span className="text-sm font-medium text-muted-foreground">From:</span>
                    <input
                        type="date"
                        className={inputClass}
                        value={filterForm.from}
                        onChange={(e) => setFilterForm((f) => ({ ...f, from: e.target.value }))}
                    />
                    <span className="text-sm font-medium text-muted-foreground">To / As Of:</span>
                    <input
                        type="date"
                        className={inputClass}
                        value={filterForm.to}
                        onChange={(e) => setFilterForm((f) => ({ ...f, to: e.target.value }))}
                    />

                    {tab === 'ledger' && (
                        <select
                            className={`${inputClass} max-w-xs`}
                            value={filterForm.account_id}
                            onChange={(e) => setFilterForm((f) => ({ ...f, account_id: e.target.value }))}
                        >
                            {accounts.map((a) => (
                                <option key={a.id} value={a.id}>
                                    {a.label}
                                </option>
                            ))}
                        </select>
                    )}

                    <Button type="submit" size="sm" variant="outline">
                        <Filter className="mr-1.5 h-3.5 w-3.5" /> Run Statement
                    </Button>
                </form>
            </Section>

            {/* Tab 1: Trial Balance */}
            {tab === 'trial_balance' && data?.rows && (
                <div>
                    <div className="mb-6 grid gap-4 sm:grid-cols-3">
                        <StatCard
                            title="Period Debits"
                            value={<MoneyDisplay amount={data.totals?.period_debit ?? 0} />}
                        />
                        <StatCard
                            title="Period Credits"
                            value={<MoneyDisplay amount={data.totals?.period_credit ?? 0} />}
                        />
                        <StatCard
                            title="Balance Verification (V-9)"
                            value={
                                data.totals?.is_balanced ? (
                                    <span className="flex items-center text-emerald-600">
                                        <CheckCircle2 className="mr-2 h-6 w-6" /> Perfectly Balanced
                                    </span>
                                ) : (
                                    <span className="text-destructive font-bold">Out of Balance</span>
                                )
                            }
                            hint="Debits equal credits across all accounts"
                        />
                    </div>

                    <Section title="General Ledger Trial Balance" description="Click any account code to drill down into its individual posting history.">
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="border-b text-left text-xs text-muted-foreground">
                                        <th className="py-2.5">Code</th>
                                        <th className="py-2.5">Account Name</th>
                                        <th className="py-2.5">Type</th>
                                        <th className="py-2.5 text-right">Opening</th>
                                        <th className="py-2.5 text-right">Period Debit</th>
                                        <th className="py-2.5 text-right">Period Credit</th>
                                        <th className="py-2.5 text-right">Closing Debit</th>
                                        <th className="py-2.5 text-right">Closing Credit</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {data.rows.map((row) => (
                                        <tr key={row.id} className="border-b hover:bg-muted/40 last:border-0">
                                            <td className="py-2.5 font-mono font-medium">
                                                <button
                                                    type="button"
                                                    onClick={() => drillAccount(row.id)}
                                                    className="text-primary underline hover:text-primary/80"
                                                    title="Drill down into account ledger"
                                                >
                                                    {row.code}
                                                </button>
                                            </td>
                                            <td className="py-2.5 font-medium">{row.name}</td>
                                            <td className="py-2.5 text-xs text-muted-foreground capitalize">{row.type}</td>
                                            <td className="py-2.5 text-right font-mono">
                                                {row.opening_balance !== 0 ? <MoneyDisplay amount={row.opening_balance} /> : '—'}
                                            </td>
                                            <td className="py-2.5 text-right font-mono">
                                                {row.period_debit > 0 ? <MoneyDisplay amount={row.period_debit} /> : '—'}
                                            </td>
                                            <td className="py-2.5 text-right font-mono">
                                                {row.period_credit > 0 ? <MoneyDisplay amount={row.period_credit} /> : '—'}
                                            </td>
                                            <td className="py-2.5 text-right font-mono font-medium">
                                                {row.closing_debit > 0 ? <MoneyDisplay amount={row.closing_debit} /> : '—'}
                                            </td>
                                            <td className="py-2.5 text-right font-mono font-medium">
                                                {row.closing_credit > 0 ? <MoneyDisplay amount={row.closing_credit} /> : '—'}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                                <tfoot>
                                    <tr className="border-t-2 font-bold">
                                        <td colSpan={4} className="py-3 text-right">Totals:</td>
                                        <td className="py-3 text-right font-mono text-base">
                                            <MoneyDisplay amount={data.totals?.period_debit ?? 0} />
                                        </td>
                                        <td className="py-3 text-right font-mono text-base">
                                            <MoneyDisplay amount={data.totals?.period_credit ?? 0} />
                                        </td>
                                        <td className="py-3 text-right font-mono text-base">
                                            <MoneyDisplay amount={data.totals?.closing_debit ?? 0} />
                                        </td>
                                        <td className="py-3 text-right font-mono text-base">
                                            <MoneyDisplay amount={data.totals?.closing_credit ?? 0} />
                                        </td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </Section>
                </div>
            )}

            {/* Tab 2: Profit & Loss */}
            {tab === 'profit_loss' && data?.revenues && (
                <div className="space-y-6">
                    <div className="grid gap-4 sm:grid-cols-3">
                        <StatCard
                            title="Total Operating Revenue"
                            value={<MoneyDisplay amount={data.total_revenue} />}
                        />
                        <StatCard
                            title="Total Operating Expenses"
                            value={<MoneyDisplay amount={data.total_expense} />}
                        />
                        <StatCard
                            title="Net Income (Profit / Loss)"
                            value={
                                <span className={data.net_income >= 0 ? 'text-emerald-600' : 'text-destructive'}>
                                    <MoneyDisplay amount={data.net_income} />
                                </span>
                            }
                            hint="Revenue minus Expenses for period"
                        />
                    </div>

                    <div className="grid gap-6 md:grid-cols-2">
                        <Section title="Operating Revenue (4000s)">
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="border-b text-left text-xs text-muted-foreground">
                                        <th className="py-2">Account</th>
                                        <th className="py-2 text-right">Amount</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {data.revenues.map((r) => (
                                        <tr key={r.id} className="border-b last:border-0">
                                            <td className="py-2">
                                                <span className="font-mono text-xs text-muted-foreground mr-2">{r.code}</span>
                                                <span className="font-medium">{r.name}</span>
                                            </td>
                                            <td className="py-2 text-right font-mono">
                                                <MoneyDisplay amount={r.amount} />
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                                <tfoot>
                                    <tr className="border-t font-bold">
                                        <td className="py-2.5">Total Revenue:</td>
                                        <td className="py-2.5 text-right font-mono text-base text-primary">
                                            <MoneyDisplay amount={data.total_revenue} />
                                        </td>
                                    </tr>
                                </tfoot>
                            </table>
                        </Section>

                        <Section title="Operating Expenses (5000s)">
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="border-b text-left text-xs text-muted-foreground">
                                        <th className="py-2">Account</th>
                                        <th className="py-2 text-right">Amount</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {data.expenses.map((e) => (
                                        <tr key={e.id} className="border-b last:border-0">
                                            <td className="py-2">
                                                <span className="font-mono text-xs text-muted-foreground mr-2">{e.code}</span>
                                                <span className="font-medium">{e.name}</span>
                                            </td>
                                            <td className="py-2 text-right font-mono">
                                                <MoneyDisplay amount={e.amount} />
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                                <tfoot>
                                    <tr className="border-t font-bold">
                                        <td className="py-2.5">Total Expenses:</td>
                                        <td className="py-2.5 text-right font-mono text-base text-destructive">
                                            <MoneyDisplay amount={data.total_expense} />
                                        </td>
                                    </tr>
                                </tfoot>
                            </table>
                        </Section>
                    </div>

                    <div className="rounded-lg border bg-card p-5">
                        <div className="flex items-center justify-between text-lg font-bold">
                            <span>Net Operating Income:</span>
                            <span className={`font-mono text-2xl ${data.net_income >= 0 ? 'text-emerald-600' : 'text-destructive'}`}>
                                <MoneyDisplay amount={data.net_income} />
                            </span>
                        </div>
                    </div>
                </div>
            )}

            {/* Tab 3: Balance Sheet */}
            {tab === 'balance_sheet' && data?.assets && (
                <div className="space-y-6">
                    <div className="grid gap-4 sm:grid-cols-3">
                        <StatCard
                            title="Total Assets"
                            value={<MoneyDisplay amount={data.total_assets} />}
                        />
                        <StatCard
                            title="Total Liabilities"
                            value={<MoneyDisplay amount={data.total_liabilities} />}
                        />
                        <StatCard
                            title="Total Equity"
                            value={<MoneyDisplay amount={data.total_equity} />}
                            hint={`Includes period net earnings: ${formatCurrency(data.retained_earnings_period)}`}
                        />
                    </div>

                    <div className="grid gap-6 md:grid-cols-2">
                        <Section title="Assets (1000s)">
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="border-b text-left text-xs text-muted-foreground">
                                        <th className="py-2">Asset Account</th>
                                        <th className="py-2 text-right">Balance</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {data.assets.map((a) => (
                                        <tr key={a.id} className="border-b last:border-0">
                                            <td className="py-2">
                                                <span className="font-mono text-xs text-muted-foreground mr-2">{a.code}</span>
                                                <span className="font-medium">{a.name}</span>
                                            </td>
                                            <td className="py-2 text-right font-mono">
                                                <MoneyDisplay amount={a.amount} />
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                                <tfoot>
                                    <tr className="border-t font-bold">
                                        <td className="py-2.5">Total Assets:</td>
                                        <td className="py-2.5 text-right font-mono text-base text-primary">
                                            <MoneyDisplay amount={data.total_assets} />
                                        </td>
                                    </tr>
                                </tfoot>
                            </table>
                        </Section>

                        <div className="space-y-6">
                            <Section title="Liabilities (2000s)">
                                <table className="w-full text-sm">
                                    <thead>
                                        <tr className="border-b text-left text-xs text-muted-foreground">
                                            <th className="py-2">Liability Account</th>
                                            <th className="py-2 text-right">Balance</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {data.liabilities.map((l) => (
                                            <tr key={l.id} className="border-b last:border-0">
                                                <td className="py-2">
                                                    <span className="font-mono text-xs text-muted-foreground mr-2">{l.code}</span>
                                                    <span className="font-medium">{l.name}</span>
                                                </td>
                                                <td className="py-2 text-right font-mono">
                                                    <MoneyDisplay amount={l.amount} />
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                    <tfoot>
                                        <tr className="border-t font-bold">
                                            <td className="py-2.5">Total Liabilities:</td>
                                            <td className="py-2.5 text-right font-mono">
                                                <MoneyDisplay amount={data.total_liabilities} />
                                            </td>
                                        </tr>
                                    </tfoot>
                                </table>
                            </Section>

                            <Section title="Equity (3000s)">
                                <table className="w-full text-sm">
                                    <thead>
                                        <tr className="border-b text-left text-xs text-muted-foreground">
                                            <th className="py-2">Equity Item</th>
                                            <th className="py-2 text-right">Balance</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {data.equity.map((eq) => (
                                            <tr key={eq.id} className="border-b last:border-0">
                                                <td className="py-2">
                                                    <span className="font-mono text-xs text-muted-foreground mr-2">{eq.code}</span>
                                                    <span className="font-medium">{eq.name}</span>
                                                </td>
                                                <td className="py-2 text-right font-mono">
                                                    <MoneyDisplay amount={eq.amount} />
                                                </td>
                                            </tr>
                                        ))}
                                        <tr className="border-b last:border-0 italic">
                                            <td className="py-2">
                                                <span className="font-medium">Current Period Net Profit / Loss</span>
                                            </td>
                                            <td className="py-2 text-right font-mono">
                                                <MoneyDisplay amount={data.retained_earnings_period} />
                                            </td>
                                        </tr>
                                    </tbody>
                                    <tfoot>
                                        <tr className="border-t font-bold">
                                            <td className="py-2.5">Total Equity:</td>
                                            <td className="py-2.5 text-right font-mono">
                                                <MoneyDisplay amount={data.total_equity} />
                                            </td>
                                        </tr>
                                    </tfoot>
                                </table>
                            </Section>
                        </div>
                    </div>

                    <div className="rounded-lg border bg-card p-5">
                        <div className="flex flex-wrap items-center justify-between gap-4">
                            <div>
                                <div className="text-xs uppercase text-muted-foreground">Fundamental Accounting Equation</div>
                                <div className="text-base font-bold">
                                    Assets ({formatCurrency(data.total_assets)}) = Liabilities &amp; Equity ({formatCurrency(data.total_liabilities_and_equity)})
                                </div>
                            </div>
                            <Badge variant={data.is_balanced ? 'success' : 'destructive'} className="text-sm py-1 px-3">
                                {data.is_balanced ? 'Balance Sheet Balanced' : `Variance: ${formatCurrency(data.difference)}`}
                            </Badge>
                        </div>
                    </div>
                </div>
            )}

            {/* Tab: Statement of Cash Flows */}
            {tab === 'cash_flow' && data?.operating && (
                <div className="space-y-6">
                    <div className="grid gap-4 sm:grid-cols-4">
                        <StatCard
                            title="Cash Inflows"
                            value={<MoneyDisplay amount={data.operating.total_inflows} />}
                            hint="Patient, insurer, & deposit receipts"
                        />
                        <StatCard
                            title="Cash Outflows"
                            value={<MoneyDisplay amount={data.operating.total_outflows} />}
                            hint="Suppliers, petty cash, & overheads"
                        />
                        <StatCard
                            title="Net Cash Flow"
                            value={
                                <span className={data.net_change >= 0 ? 'text-emerald-600' : 'text-destructive'}>
                                    <MoneyDisplay amount={data.net_change} />
                                </span>
                            }
                            hint="Operating + Investing + Financing"
                        />
                        <StatCard
                            title="Closing Cash & Bank"
                            value={<MoneyDisplay amount={data.closing_cash} />}
                            hint={`Opening: ${formatCurrency(data.opening_cash)}`}
                        />
                    </div>

                    <div className="grid gap-6 md:grid-cols-2">
                        <Section title="Cash Inflows (Receipts)">
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="border-b text-left text-xs text-muted-foreground">
                                        <th className="py-2">Source</th>
                                        <th className="py-2 text-right">Amount</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr className="border-b">
                                        <td className="py-2 font-medium">Patient Direct Collections</td>
                                        <td className="py-2 text-right font-mono"><MoneyDisplay amount={data.operating.inflows.patient_collections} /></td>
                                    </tr>
                                    <tr className="border-b">
                                        <td className="py-2 font-medium">Insurer / Sponsor Claim Remittances</td>
                                        <td className="py-2 text-right font-mono"><MoneyDisplay amount={data.operating.inflows.claim_remittances} /></td>
                                    </tr>
                                    <tr className="border-b">
                                        <td className="py-2 font-medium">Patient Deposits Received</td>
                                        <td className="py-2 text-right font-mono"><MoneyDisplay amount={data.operating.inflows.patient_deposits} /></td>
                                    </tr>
                                    <tr className="border-b last:border-0">
                                        <td className="py-2 font-medium">Other Operating Inflows</td>
                                        <td className="py-2 text-right font-mono"><MoneyDisplay amount={data.operating.inflows.other_receipts} /></td>
                                    </tr>
                                </tbody>
                                <tfoot>
                                    <tr className="border-t font-bold">
                                        <td className="py-2.5">Total Inflows:</td>
                                        <td className="py-2.5 text-right font-mono text-base text-primary">
                                            <MoneyDisplay amount={data.operating.total_inflows} />
                                        </td>
                                    </tr>
                                </tfoot>
                            </table>
                        </Section>

                        <Section title="Cash Outflows (Disbursements)">
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="border-b text-left text-xs text-muted-foreground">
                                        <th className="py-2">Application</th>
                                        <th className="py-2 text-right">Amount</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr className="border-b">
                                        <td className="py-2 font-medium">Supplier Disbursements (AP)</td>
                                        <td className="py-2 text-right font-mono"><MoneyDisplay amount={data.operating.outflows.supplier_disbursements} /></td>
                                    </tr>
                                    <tr className="border-b">
                                        <td className="py-2 font-medium">Operating Expenses &amp; Petty Cash</td>
                                        <td className="py-2 text-right font-mono"><MoneyDisplay amount={data.operating.outflows.operating_expenses} /></td>
                                    </tr>
                                    <tr className="border-b">
                                        <td className="py-2 font-medium">Patient Billing &amp; Deposit Refunds</td>
                                        <td className="py-2 text-right font-mono"><MoneyDisplay amount={data.operating.outflows.patient_refunds} /></td>
                                    </tr>
                                    <tr className="border-b last:border-0">
                                        <td className="py-2 font-medium">Other Operating Outflows</td>
                                        <td className="py-2 text-right font-mono"><MoneyDisplay amount={data.operating.outflows.other_payments} /></td>
                                    </tr>
                                </tbody>
                                <tfoot>
                                    <tr className="border-t font-bold">
                                        <td className="py-2.5">Total Outflows:</td>
                                        <td className="py-2.5 text-right font-mono text-base text-destructive">
                                            <MoneyDisplay amount={data.operating.total_outflows} />
                                        </td>
                                    </tr>
                                </tfoot>
                            </table>
                        </Section>
                    </div>

                    <div className="rounded-lg border bg-card p-5">
                        <div className="space-y-2 text-sm">
                            <div className="flex justify-between border-b pb-2">
                                <span className="font-semibold">Net Cash from Operating Activities:</span>
                                <span className="font-mono font-bold"><MoneyDisplay amount={data.operating.net} /></span>
                            </div>
                            <div className="flex justify-between border-b pb-2 text-muted-foreground">
                                <span>Net Cash from Investing Activities (CapEx):</span>
                                <span className="font-mono"><MoneyDisplay amount={data.investing.net} /></span>
                            </div>
                            <div className="flex justify-between border-b pb-2 text-muted-foreground">
                                <span>Net Cash from Financing Activities:</span>
                                <span className="font-mono"><MoneyDisplay amount={data.financing.net} /></span>
                            </div>
                            <div className="flex justify-between pt-2 text-base font-bold">
                                <span>Net Change in Cash &amp; Cash Equivalents:</span>
                                <span className={`font-mono ${data.net_change >= 0 ? 'text-emerald-600' : 'text-destructive'}`}>
                                    <MoneyDisplay amount={data.net_change} />
                                </span>
                            </div>
                            <div className="flex justify-between text-xs text-muted-foreground">
                                <span>Beginning Balance: {formatCurrency(data.opening_cash)} + Net Change: {formatCurrency(data.net_change)}</span>
                                <span className="font-semibold text-foreground">Ending Cash &amp; Bank: {formatCurrency(data.closing_cash)}</span>
                            </div>
                        </div>
                    </div>
                </div>
            )}

            {/* Tab: Cost Center & Departmental Performance */}
            {tab === 'cost_center' && data?.rows && (
                <div className="space-y-6">
                    <div className="grid gap-4 sm:grid-cols-3">
                        <StatCard
                            title="Departmental Revenue"
                            value={<MoneyDisplay amount={data.totals.revenue} />}
                        />
                        <StatCard
                            title="Departmental Expenses"
                            value={<MoneyDisplay amount={data.totals.expense} />}
                        />
                        <StatCard
                            title="Net Contribution Margin"
                            value={
                                <span className={data.totals.net_operating_income >= 0 ? 'text-emerald-600' : 'text-destructive'}>
                                    <MoneyDisplay amount={data.totals.net_operating_income} />
                                </span>
                            }
                            hint="Total Revenue minus Total Expenses"
                        />
                    </div>

                    <Section
                        title="Departmental P&amp;L Breakdown"
                        description="Revenue, expense, and operating contribution margin analyzed per cost center."
                    >
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="border-b text-left text-xs text-muted-foreground">
                                        <th className="py-2.5">Code</th>
                                        <th className="py-2.5">Department / Cost Center</th>
                                        <th className="py-2.5 text-right">Attributed Revenue</th>
                                        <th className="py-2.5 text-right">Attributed Expenses</th>
                                        <th className="py-2.5 text-right font-bold text-foreground">Contribution Margin</th>
                                        <th className="py-2.5 text-right">Margin %</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {data.rows.map((row, idx) => (
                                        <tr key={idx} className="border-b hover:bg-muted/40 last:border-0">
                                            <td className="py-2.5 font-mono text-xs text-muted-foreground">{row.code ?? '—'}</td>
                                            <td className="py-2.5 font-medium">{row.name}</td>
                                            <td className="py-2.5 text-right font-mono">
                                                {row.revenue > 0 ? <MoneyDisplay amount={row.revenue} /> : '—'}
                                            </td>
                                            <td className="py-2.5 text-right font-mono">
                                                {row.expense > 0 ? <MoneyDisplay amount={row.expense} /> : '—'}
                                            </td>
                                            <td className="py-2.5 text-right font-mono font-bold">
                                                <span className={row.margin >= 0 ? 'text-emerald-600' : 'text-destructive'}>
                                                    <MoneyDisplay amount={row.margin} />
                                                </span>
                                            </td>
                                            <td className="py-2.5 text-right">
                                                {row.revenue > 0 ? (
                                                    <Badge variant={row.margin >= 0 ? 'success' : 'destructive'} className="text-[11px]">
                                                        {row.margin_percent}%
                                                    </Badge>
                                                ) : '—'}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                                <tfoot>
                                    <tr className="border-t-2 font-bold">
                                        <td colSpan={2} className="py-3 text-right">Organization Totals:</td>
                                        <td className="py-3 text-right font-mono text-base text-primary">
                                            <MoneyDisplay amount={data.totals.revenue} />
                                        </td>
                                        <td className="py-3 text-right font-mono text-base text-destructive">
                                            <MoneyDisplay amount={data.totals.expense} />
                                        </td>
                                        <td className="py-3 text-right font-mono text-base font-bold">
                                            <span className={data.totals.net_operating_income >= 0 ? 'text-emerald-600' : 'text-destructive'}>
                                                <MoneyDisplay amount={data.totals.net_operating_income} />
                                            </span>
                                        </td>
                                        <td></td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </Section>
                </div>
            )}

            {/* Tab 4: Account Ledger Drilldown */}
            {tab === 'ledger' && data?.account && (
                <div className="space-y-6">
                    <div className="grid gap-4 sm:grid-cols-4">
                        <StatCard
                            title="Opening Balance"
                            value={<MoneyDisplay amount={data.opening_balance} />}
                        />
                        <StatCard
                            title="Period Debits"
                            value={<MoneyDisplay amount={data.period_debit} />}
                        />
                        <StatCard
                            title="Period Credits"
                            value={<MoneyDisplay amount={data.period_credit} />}
                        />
                        <StatCard
                            title="Closing Balance"
                            value={<MoneyDisplay amount={data.closing_balance} />}
                            hint={`Normal side: ${data.account.normal_side}`}
                        />
                    </div>

                    <Section
                        title={`Account Ledger: ${data.account.code} - ${data.account.name}`}
                        description={`All debit and credit postings for account ${data.account.code} (${data.account.type}).`}
                    >
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="border-b text-left text-xs text-muted-foreground">
                                        <th className="py-2.5">Date</th>
                                        <th className="py-2.5">Voucher #</th>
                                        <th className="py-2.5">Memo / Description</th>
                                        <th className="py-2.5">Cost Center</th>
                                        <th className="py-2.5 text-right">Debit</th>
                                        <th className="py-2.5 text-right">Credit</th>
                                        <th className="py-2.5 text-right font-bold text-foreground">Running Balance</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr className="border-b bg-muted/20 italic">
                                        <td className="py-2.5" colSpan={4}>Opening Balance:</td>
                                        <td className="py-2.5 text-right" colSpan={2}></td>
                                        <td className="py-2.5 text-right font-mono font-semibold">
                                            <MoneyDisplay amount={data.opening_balance} />
                                        </td>
                                    </tr>
                                    {data.lines?.map((line) => (
                                        <tr key={line.id} className="border-b hover:bg-muted/40 last:border-0">
                                            <td className="py-2.5 whitespace-nowrap">{formatDate(line.entry_date)}</td>
                                            <td className="py-2.5 font-mono font-medium">
                                                <Link
                                                    href={url(`finance/journals/${line.entry_id}`)}
                                                    className="text-primary underline hover:text-primary/80"
                                                >
                                                    {line.entry_number}
                                                </Link>
                                            </td>
                                            <td className="py-2.5">
                                                <div>{line.memo}</div>
                                                {line.source_type && (
                                                    <div className="text-xs text-muted-foreground">
                                                        Source: {line.source_type} #{line.source_id}
                                                    </div>
                                                )}
                                            </td>
                                            <td className="py-2.5 text-muted-foreground">{line.cost_center ?? '—'}</td>
                                            <td className="py-2.5 text-right font-mono">
                                                {line.debit > 0 ? <MoneyDisplay amount={line.debit} /> : '—'}
                                            </td>
                                            <td className="py-2.5 text-right font-mono">
                                                {line.credit > 0 ? <MoneyDisplay amount={line.credit} /> : '—'}
                                            </td>
                                            <td className="py-2.5 text-right font-mono font-medium">
                                                <MoneyDisplay amount={line.balance} />
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                                <tfoot>
                                    <tr className="border-t font-bold">
                                        <td colSpan={4} className="py-3 text-right">Period Totals:</td>
                                        <td className="py-3 text-right font-mono text-base">
                                            <MoneyDisplay amount={data.period_debit} />
                                        </td>
                                        <td className="py-3 text-right font-mono text-base">
                                            <MoneyDisplay amount={data.period_credit} />
                                        </td>
                                        <td className="py-3 text-right font-mono text-base text-primary">
                                            <MoneyDisplay amount={data.closing_balance} />
                                        </td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </Section>
                </div>
            )}
        </AppLayout>
    );
}
