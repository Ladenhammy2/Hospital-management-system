import { router } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { Breadcrumbs } from '@/src/components/layout/breadcrumbs';
import { Button } from '@/src/components/ui/buttons';

/**
 * Shared page header — every page renders title, breadcrumbs and
 * actions through this for a consistent top-of-page layout.
 * Includes a back button that returns to the previous page, or to
 * the dashboard when there is no history (fresh page load).
 */
export function PageHeader({ title, description, breadcrumbs = [], actions }) {
    const goBack = () => {
        if (window.history.length > 1) {
            window.history.back();
        } else {
            router.visit(route('dashboard'));
        }
    };

    return (
        <div className="mb-6 flex flex-wrap items-start justify-between gap-4">
            <div className="flex items-start gap-2">
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    onClick={goBack}
                    aria-label="Back"
                    className="mt-0.5 h-8 w-8 shrink-0 text-muted-foreground hover:text-foreground"
                >
                    <ArrowLeft />
                </Button>
                <div className="space-y-1">
                    <Breadcrumbs items={breadcrumbs} />
                    <h1 className="text-2xl font-bold tracking-tight">{title}</h1>
                    {description && <p className="text-sm text-muted-foreground">{description}</p>}
                </div>
            </div>
            {actions && <div className="flex items-center gap-2">{actions}</div>}
        </div>
    );
}
