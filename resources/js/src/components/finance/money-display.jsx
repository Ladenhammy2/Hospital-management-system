import { cn } from '@/src/lib/utils';
import { formatCurrency } from '@/src/lib/formatters';

/**
 * THE shared money renderer — never format money by hand; always use
 * this component or formatCurrency() so the default currency and
 * decimal precision apply everywhere (project rule).
 */
export function MoneyDisplay({ amount, className }) {
    return (
        <span className={cn('font-medium tabular-nums', className)}>
            {formatCurrency(amount)}
        </span>
    );
}
