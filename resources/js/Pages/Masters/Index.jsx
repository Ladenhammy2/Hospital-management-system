import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Card, CardContent } from '@/src/components/ui/cards';
import { Badge } from '@/src/components/ui/badges';
import { Database } from 'lucide-react';

/** A4.x master placeholder — real CRUD lands per the development plan. */
export default function MasterPlaceholder({ master }) {
    return (
        <AppLayout
            title={master.title}
            description={master.blurb}
            breadcrumbs={[
                { label: 'Masters' },
                { label: master.title },
            ]}
        >
            <Card className="border-dashed">
                <CardContent className="flex flex-col items-center gap-3 py-16 text-center">
                    <span className="flex h-12 w-12 items-center justify-center rounded-xl bg-muted">
                        <Database className="h-6 w-6 text-muted-foreground" />
                    </span>
                    <div className="flex items-center gap-2">
                        <h2 className="text-lg font-semibold">{master.title}</h2>
                        <Badge variant="outline">{master.key}</Badge>
                    </div>
                    <p className="max-w-md text-sm text-muted-foreground">
                        This master list is being built. It will provide the dropdown values used by
                        patient registration and reporting.
                    </p>
                </CardContent>
            </Card>
        </AppLayout>
    );
}
