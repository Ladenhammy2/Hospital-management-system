import { Printer } from 'lucide-react';
import { Button } from '@/src/components/ui/buttons';

/** Print trigger — prints the named PrintableArea region only. */
export function PrintButton({ label = 'Print', variant = 'outline', ...props }) {
    return (
        <Button variant={variant} onClick={() => window.print()} {...props}>
            <Printer /> {label}
        </Button>
    );
}
