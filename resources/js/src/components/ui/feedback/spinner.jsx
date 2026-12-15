import { Loader2 } from 'lucide-react';
import { cn } from '@/src/lib/utils';

export function Spinner({ className }) {
    return <Loader2 className={cn('h-5 w-5 animate-spin text-muted-foreground', className)} />;
}

/** Full-area loading state for pages/panels. */
export function LoadingState({ label = 'Loading…' }) {
    return (
        <div className="flex h-40 flex-col items-center justify-center gap-2 text-muted-foreground">
            <Spinner />
            <p className="text-sm">{label}</p>
        </div>
    );
}
