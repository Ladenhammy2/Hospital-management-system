import { X } from 'lucide-react';
import { Badge } from '@/src/components/ui/badges';
import { FormField } from '@/src/components/ui/forms';
import { Input } from '@/src/components/ui/inputs';

/**
 * ICD-10 diagnosis picker — type to search, select to tag, remove to
 * delete. Values: [{ code, description }]
 */
export function DiagnosisPicker({ value = [], options = [], onSearch, onChange, error }) {
    const add = (dx) => {
        if (!value.some((v) => v.code === dx.code)) onChange([...value, dx]);
    };
    const remove = (code) => onChange(value.filter((v) => v.code !== code));

    return (
        <FormField label="Diagnoses (ICD-10)" error={error}>
            <div className="space-y-2">
                <div className="flex flex-wrap gap-1">
                    {value.map((dx) => (
                        <Badge key={dx.code} variant="secondary" className="gap-1">
                            {dx.code} — {dx.description}
                            <button type="button" onClick={() => remove(dx.code)}>
                                <X className="h-3 w-3" />
                            </button>
                        </Badge>
                    ))}
                </div>
                <Input
                    placeholder="Search ICD-10 code or description…"
                    onChange={(e) => onSearch?.(e.target.value)}
                    onKeyDown={(e) => {
                        if (e.key === 'Enter' && options[0]) {
                            e.preventDefault();
                            add(options[0]);
                        }
                    }}
                />
                {options.length > 0 && (
                    <ul className="max-h-48 overflow-y-auto rounded-md border">
                        {options.map((dx) => (
                            <li key={dx.code}>
                                <button
                                    type="button"
                                    className="w-full px-3 py-1.5 text-left text-sm hover:bg-accent"
                                    onClick={() => add(dx)}
                                >
                                    <span className="font-mono font-medium">{dx.code}</span>{' '}
                                    {dx.description}
                                </button>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </FormField>
    );
}
