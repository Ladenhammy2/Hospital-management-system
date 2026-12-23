import { router } from '@inertiajs/react';
import { Download, ShieldCheck } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { DateRangePicker } from '@/src/components/ui/inputs';
import { EmptyState } from '@/src/components/ui/feedback';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDateTime, formatNumber } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

/** I-10 — the controlled-drug register. Append-only: every C-8 issue
 *  posts a row with a running per-batch balance (reconciliation
 *  target). No edit UI exists by design — corrections go through
 *  counter-movements. */
export default function ControlledRegister({ store, rows, filters }) {
    const { can } = usePermissions();

    const columns = [
        {
            accessorKey: 'at', header: 'At',
            cell: ({ getValue }) => <span className="text-xs text-muted-foreground">{formatDateTime(getValue())}</span>,
        },
        {
            accessorKey: 'drug', header: 'Drug',
            cell: ({ row }) => (
                <div className="flex flex-col">
                    <span className="font-medium">{row.original.drug}</span>
                    <span className="font-mono text-xs text-muted-foreground">batch {row.original.batch ?? '—'}</span>
                </div>
            ),
        },
        {
            accessorKey: 'type', header: 'Type',
            cell: ({ getValue }) => <Badge variant="outline">{getValue().replace('_', ' ').toUpperCase()}</Badge>,
        },
        {
            accessorKey: 'quantity', header: 'Qty',
            cell: ({ getValue }) => (
                <span className={cn('font-mono text-sm font-medium', getValue() < 0 ? 'text-red-700' : 'text-emerald-700')}>
                    {getValue() > 0 ? '+' : ''}{formatNumber(getValue())}
                </span>
            ),
        },
        {
            accessorKey: 'balance_after', header: 'Balance after',
            cell: ({ getValue }) => <span className="font-mono text-sm">{formatNumber(getValue())}</span>,
        },
        {
            accessorKey: 'patient', header: 'Patient',
            cell: ({ row }) => (
                <div className="flex flex-col">
                    <span className="text-sm">{row.original.patient}</span>
                    <span className="font-mono text-xs text-muted-foreground">{row.original.mrn ?? ''}</span>
                </div>
            ),
        },
        { accessorKey: 'prescriber', header: 'Prescriber', cell: ({ getValue }) => <span className="text-xs">{getValue() ?? '—'}</span> },
        { accessorKey: 'pharmacist', header: 'Pharmacist', cell: ({ getValue }) => <span className="text-xs">{getValue()}</span> },
        {
            accessorKey: 'witness', header: 'Witness',
            cell: ({ getValue }) => getValue()
                ? <Badge variant="outline" className="text-[10px]">{getValue()}</Badge>
                : <span className="text-xs text-muted-foreground">—</span>,
        },
    ];

    return (
        <AppLayout
            title="Controlled drug register"
            description={`${store.name} — append-only C-8 issue log with running batch balances (I-10).`}
            breadcrumbs={[{ label: 'Pharmacy' }, { label: 'Controlled register' }]}
        >
            <div className="mb-4 grid grid-cols-2 gap-4 md:grid-cols-4">
                <StatCard title="Register rows" value={rows.length} icon={ShieldCheck} />
                <StatCard title="Drugs involved"
                    value={new Set(rows.map((r) => r.drug)).size} icon={ShieldCheck} />
            </div>

            <div className="mb-3 flex flex-wrap items-center gap-2">
                <DateRangePicker className="w-72" value={{ from: filters?.from ?? '', to: filters?.to ?? '' }}
                    onChange={(r) => router.get(url('pharmacy/controlled-register'), {
                        from: r.from || undefined, to: r.to || undefined,
                    }, { preserveState: true, preserveScroll: true })} />
            </div>

            <Section
                title={`Entries (${rows.length})`}
                actions={can('B8.6.export') && rows.length > 0 && (
                    <Button asChild size="sm" variant="outline">
                        <a href={url('pharmacy/controlled-register-export')}>
                            <Download className="h-4 w-4" /> Export CSV
                        </a>
                    </Button>
                )}
            >
                {rows.length === 0 ? (
                    <EmptyState icon={ShieldCheck} title="No controlled issues yet"
                        description="Every controlled-drug dispense writes a row here with its witness and running balance." />
                ) : (
                    <DataTable columns={columns} data={rows} pageSize={20}
                        searchPlaceholder="Search drug, patient, batch or user…" />
                )}
            </Section>
        </AppLayout>
    );
}
