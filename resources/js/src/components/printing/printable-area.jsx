import { cn } from '@/src/lib/utils';

/**
 * Printable region — content renders normally on screen and becomes
 * the only visible area when printing (receipts, lab reports, scripts).
 */
export function PrintableArea({ children, className }) {
    return <div className={cn('print:block', className)}>{children}</div>;
}
