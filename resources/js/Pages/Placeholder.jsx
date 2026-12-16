import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Badge } from '@/src/components/ui/badges';
import { Construction } from 'lucide-react';

/** Placeholder page — a real route + permission gate so the sidebar
 *  links land somewhere honest while the module is being built. */
export default function Placeholder({ section, title, description, pageKey }) {
    return (
        <AppLayout
            title={title}
            description={description}
            breadcrumbs={[{ label: section }, { label: title }]}
        >
            <div className="mx-auto max-w-lg rounded-xl border border-dashed border-border bg-card p-10 text-center">
                <div className="mx-auto mb-4 flex h-12 w-12 items-center justify-center rounded-full bg-[#0d6b58]/10">
                    <Construction className="h-6 w-6 text-[#0d6b58]" />
                </div>
                <Badge variant="outline" className="mb-3">{pageKey}</Badge>
                <h3 className="text-lg font-semibold">Under construction</h3>
                <p className="mt-1.5 text-sm text-muted-foreground">{description}</p>
            </div>
        </AppLayout>
    );
}
