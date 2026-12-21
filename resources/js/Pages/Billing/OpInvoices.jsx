import { useState } from 'react';
import { router } from '@inertiajs/react';
import { FileText, Search, Wallet } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { PatientSearch } from '@/src/components/medical/patient';
import { Badge } from '@/src/components/ui/badges';
import { EmptyState } from '@/src/components/ui/feedback';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const statusVariant = { unpaid: 'warning', part_paid: 'info', paid: 'success' };

/** B9.1 — OP invoices: a patient-centric view of the register. Pick a
 *  patient (search or the list below) to fold every live bill —
 *  consultation, labs, imaging, pharmacy — into one consolidated
 *  invoice with the running paid/balance totals. */
export default function OpInvoices({ patients }) {
    const [results, setResults] = useState([]);

    const search = async (q) => {
        if (!q || q.length < 2) { setResults([]); return; }
        const res = await fetch(url(`billing/invoices/patient-search?q=${encodeURIComponent(q)}`));
        if (res.ok) setResults((await res.json()).rows ?? []);
    };

    const open = (id) => router.get(url(`billing/op-invoice/${id}`));

    const columns = [
        {
            accessorKey: 'name', header: 'Patient',
            cell: ({ row }) => (
                <button onClick={() => open(row.original.patient_id)} className="text-left">
                    <div className="font-medium text-primary hover:underline">{row.original.name}</div>
                    <div className="font-mono text-xs text-muted-foreground">{row.original.mrn}</div>
                </button>
            ),
        },
        {
            accessorKey: 'invoices', header: 'Bills',
            cell: ({ getValue }) => <span className="text-sm tabular-nums">{getValue()}</span>,
        },
        {
            accessorKey: 'billed', header: 'Billed',
            cell: ({ getValue }) => <MoneyDisplay amount={getValue()} />,
        },
        {
            accessorKey: 'due', header: 'Balance',
            cell: ({ getValue }) => getValue() > 0
                ? <span className="font-medium text-amber-700"><MoneyDisplay amount={getValue()} /></span>
                : <MoneyDisplay amount={getValue()} />,
        },
        {
            accessorKey: 'status', header: 'Payment',
            cell: ({ getValue }) => (
                <Badge variant={statusVariant[getValue()] ?? 'outline'}>
                    {getValue().replace('_', ' ')}
                </Badge>
            ),
        },
        {
            accessorKey: 'last', header: 'Last bill',
            cell: ({ getValue }) => <span className="text-sm">{formatDateTime(getValue())}</span>,
        },
    ];

    return (
        <AppLayout
            title="OP invoices"
            description="Pick a patient to fold every live bill — consultation, labs, imaging, pharmacy — into one consolidated outpatient invoice."
            breadcrumbs={[{ label: 'Billing' }, { label: 'OP Invoices' }]}
        >
            <Section title="Find a patient" icon={Search}
                description="Search by name, MRN or phone — or pick from the billed patients below.">
                <div className="max-w-md">
                    <PatientSearch results={results} onSearch={search} onSelect={(p) => open(p.id)} />
                </div>
            </Section>

            <Section title="Patients with live bills" icon={Wallet} count={patients.length || null}
                description="Every registered patient holding at least one non-cancelled invoice.">
                {patients.length === 0 ? (
                    <EmptyState icon={FileText} title="No OP invoices yet"
                        description="Bills appear here the moment a consult fee, order, or dispensation is raised." />
                ) : (
                    <DataTable columns={columns} data={patients} pageSize={15}
                        searchPlaceholder="Search patient…" />
                )}
            </Section>
        </AppLayout>
    );
}
