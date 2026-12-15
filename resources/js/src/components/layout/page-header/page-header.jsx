import { Breadcrumbs } from '@/src/components/layout/breadcrumbs';

/**
 * Shared page header — every page renders title, breadcrumbs and
 * actions through this for a consistent top-of-page layout.
 */
export function PageHeader({ title, description, breadcrumbs = [], actions }) {
    return (
        <div className="mb-6 flex flex-wrap items-start justify-between gap-4">
            <div className="space-y-1">
                <Breadcrumbs items={breadcrumbs} />
                <h1 className="text-2xl font-bold tracking-tight">{title}</h1>
                {description && <p className="text-sm text-muted-foreground">{description}</p>}
            </div>
            {actions && <div className="flex items-center gap-2">{actions}</div>}
        </div>
    );
}
