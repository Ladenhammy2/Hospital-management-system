import { router } from '@inertiajs/react';
import { ArrowDownToLine } from 'lucide-react';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { DateRangePicker } from '@/src/components/ui/inputs';
import { usePermissions } from '@/src/hooks/use-permissions';
import { url } from '@/src/lib/url';

const clean = (params) =>
    Object.fromEntries(Object.entries(params).filter(([, v]) => v !== undefined && v !== null && v !== ''));

/** Shared report filter bar — date range + dimension selects + an
 *  export link gated on the page's export cap. Every report page uses
 *  this so filtering, query params, and the -export convention stay
 *  uniform (K-8). `selects` entries: {key, label, value, options,
 *  placeholder, className}. `onApply(patch)` overrides the default
 *  router.get when a page must transform the patch first. */
export function ReportToolbar({
    route,
    filters = {},
    selects = [],
    extra = {},
    export: exportSpec,
    onApply,
    children,
}) {
    const { can } = usePermissions();

    const apply = onApply ?? ((patch) =>
        router.get(url(route), clean({ ...filters, ...extra, ...patch }), { preserveState: true }));

    const exportHref = exportSpec?.url
        ? `${url(exportSpec.url)}?${new URLSearchParams(clean({ ...filters, ...extra })).toString()}`
        : null;

    return (
        <div className="mb-4 flex flex-wrap items-end justify-between gap-3">
            <div className="flex flex-wrap items-end gap-2">
                <div>
                    <label className="mb-1 block text-xs font-medium text-muted-foreground">Dates</label>
                    <DateRangePicker
                        value={{ from: filters.from, to: filters.to }}
                        onChange={({ from, to }) => apply({ from: from || undefined, to: to || undefined })}
                    />
                </div>
                {selects.map((s) => (
                    <div key={s.key}>
                        <label className="mb-1 block text-xs font-medium text-muted-foreground">{s.label}</label>
                        <SearchableSelect
                            value={s.value ?? ''}
                            onChange={(v) => apply({ [s.key]: v || undefined })}
                            options={s.options}
                            placeholder={s.placeholder}
                            className={s.className ?? 'w-52'}
                        />
                    </div>
                ))}
                {children}
            </div>
            {exportHref && (!exportSpec.cap || can(exportSpec.cap)) && (
                <Button size="sm" variant="outline" asChild>
                    <a href={exportHref}>
                        <ArrowDownToLine className="h-4 w-4" /> {exportSpec.label ?? 'Export CSV'}
                    </a>
                </Button>
            )}
        </div>
    );
}
