import { Badge } from '@/src/components/ui/badges';
import { FormField } from '@/src/components/ui/forms';
import { Input } from '@/src/components/ui/inputs';

/**
 * Lab test order — pick tests from the catalogue; each selected test
 * shows its price formatted with the default currency.
 */
export function LabOrderForm({ tests = [], selected = [], onSearch, onToggle, formatPrice }) {
    return (
        <FormField label="Laboratory tests">
            <Input placeholder="Search tests…" onChange={(e) => onSearch?.(e.target.value)} />
            <div className="mt-2 flex flex-wrap gap-1">
                {tests.map((t) => {
                    const active = selected.includes(t.id);
                    return (
                        <button key={t.id} type="button" onClick={() => onToggle(t.id)}>
                            <Badge variant={active ? 'default' : 'outline'}>
                                {t.name}
                                {formatPrice && ` · ${formatPrice(t.price)}`}
                            </Badge>
                        </button>
                    );
                })}
            </div>
        </FormField>
    );
}
