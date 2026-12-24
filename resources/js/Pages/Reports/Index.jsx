import { Link } from '@inertiajs/react';
import {
    Activity, Banknote, Boxes, Bug, ChevronRight, ClipboardList, FileDown,
    FileSearch, FileText, FlaskConical, HandCoins, LayoutDashboard, PackageSearch,
    PackageX, ReceiptText, Scale, ScrollText, ShieldAlert, Stethoscope, Timer,
    Users, Wallet,
} from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { Badge } from '@/src/components/ui/badges';
import { EmptyState } from '@/src/components/ui/feedback';
import { BarChart3 } from 'lucide-react';
import { url } from '@/src/lib/url';

const ICONS = {
    Activity, Banknote, Boxes, Bug, ClipboardList, FileDown, FileSearch, FileText,
    FlaskConical, HandCoins, LayoutDashboard, PackageSearch, PackageX, ReceiptText,
    Scale, ScrollText, ShieldAlert, Stethoscope, Timer, Users, Wallet,
};

/** B14 — reporting hub. The server filters config/reports.php to the
 *  entries the actor can view (per-key gating lives on the report
 *  routes themselves); `available: false` entries preview B14.x reports
 *  still to ship. */
export default function ReportsIndex({ groups }) {
    return (
        <AppLayout
            title="Reports"
            description="Every report you have access to, grouped by area."
            breadcrumbs={[{ label: 'Reports' }]}
        >
            {groups.length === 0 ? (
                <EmptyState
                    icon={BarChart3}
                    title="No reports available"
                    description="Your roles don't grant access to any report yet — ask an administrator to grant a reporting permission."
                />
            ) : (
                <div className="space-y-4">
                    {groups.map((group) => (
                        <Section key={group.label} title={group.label}>
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
                                {group.entries.map((entry) => (
                                    <ReportTile key={entry.key} entry={entry} />
                                ))}
                            </div>
                        </Section>
                    ))}
                </div>
            )}
        </AppLayout>
    );
}

function ReportTile({ entry }) {
    const Icon = ICONS[entry.icon] ?? FileText;

    const inner = (
        <>
            <div className="flex items-start justify-between gap-2">
                <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-teal-50 text-teal-700">
                    <Icon className="h-4.5 w-4.5" />
                </div>
                {!entry.available && <Badge variant="secondary">Coming soon</Badge>}
            </div>
            <div className="mt-3 flex items-center gap-1.5">
                <span className="text-sm font-semibold">{entry.title}</span>
                {entry.available && <ChevronRight className="h-4 w-4 text-muted-foreground" />}
            </div>
            <p className="mt-1 text-xs leading-5 text-muted-foreground">{entry.description}</p>
        </>
    );

    const cls = 'block rounded-xl border p-4 transition-colors';
    if (!entry.available) {
        return <div className={`${cls} border-dashed opacity-70`}>{inner}</div>;
    }

    return (
        <Link href={url(entry.route)} className={`${cls} hover:border-teal-400 hover:bg-teal-50/40`}>
            {inner}
        </Link>
    );
}
