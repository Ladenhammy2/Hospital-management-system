import { Badge } from '@/src/components/ui/badges';

const FLAG_VARIANTS = {
    normal: 'success',
    low: 'warning',
    high: 'warning',
    critical_low: 'destructive',
    critical_high: 'destructive',
    abnormal: 'destructive',
};

/** Lab result flag badge — normal/low/high/critical indicators. */
export function LabResultBadge({ flag = 'normal', value, unit }) {
    return (
        <Badge variant={FLAG_VARIANTS[flag] || 'secondary'}>
            {value != null ? `${value}${unit ? ` ${unit}` : ''} ` : ''}
            {flag.replace('_', ' ')}
        </Badge>
    );
}
