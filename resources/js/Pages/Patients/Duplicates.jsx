import { Link } from '@inertiajs/react';
import { ArrowRight, GitMerge, Search } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { formatDate } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

function Card({ p }) {
    return (
        <div className="min-w-0 flex-1 rounded-md border bg-gray-50/60 px-4 py-3">
            <p className="font-medium">{p.name}</p>
            <p className="text-sm text-muted-foreground">
                {p.mrn}
                {p.dob ? ` · ${formatDate(p.dob)}` : ''}
                {p.phone ? ` · ${p.phone}` : ''}
            </p>
        </div>
    );
}

/** B1.4 — detected duplicate pairs across the company. Reviewing a
 *  pair opens the merge workspace; merging requires the edit
 *  capability and is audited on both records. */
export default function Duplicates({ pairs }) {
    return (
        <AppLayout
            title="Duplicates & merge"
            description="Records flagged as likely duplicates by name + date of birth, phone or ID number. Merge keeps one record and retires the other — never deletes."
            breadcrumbs={[{ label: 'Patients', href: url('patients') }, { label: 'Duplicates & merge' }]}
            actions={
                <Button asChild variant="outline" size="sm">
                    <Link href={url('patients/merge')}>
                        <Search className="h-4 w-4" /> Pick records manually
                    </Link>
                </Button>
            }
        >
            {pairs.length === 0 ? (
                <div className="rounded-lg border bg-white px-6 py-16 text-center shadow-sm">
                    <GitMerge className="mx-auto h-8 w-8 text-muted-foreground" />
                    <p className="mt-3 font-medium">No duplicates detected</p>
                    <p className="mt-1 text-sm text-muted-foreground">
                        The scan found no pairs sharing name + date of birth, phone or ID number.
                    </p>
                </div>
            ) : (
                <div className="space-y-4">
                    {pairs.map((pair) => (
                        <div key={`${pair.a.id}-${pair.b.id}`}
                            className="flex flex-wrap items-center gap-3 rounded-lg border bg-white p-4 shadow-sm">
                            <Card p={pair.a} />
                            <ArrowRight className="h-5 w-5 shrink-0 text-muted-foreground" />
                            <Card p={pair.b} />
                            <div className="flex w-full flex-wrap items-center justify-between gap-2 border-t pt-3 sm:w-auto sm:flex-col sm:items-end sm:border-0 sm:pt-0">
                                <div className="flex flex-wrap gap-1">
                                    {pair.reasons.map((r) => (
                                        <Badge key={r} variant="warning">{r}</Badge>
                                    ))}
                                </div>
                                <Button asChild size="sm">
                                    <Link href={url(`patients/merge?keep=${pair.a.id}&drop=${pair.b.id}`)}>
                                        <GitMerge className="h-4 w-4" /> Review merge
                                    </Link>
                                </Button>
                            </div>
                        </div>
                    ))}
                </div>
            )}
        </AppLayout>
    );
}
