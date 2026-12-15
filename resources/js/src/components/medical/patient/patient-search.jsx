import { Search } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Input } from '@/src/components/ui/inputs';
import { useDebounce } from '@/src/hooks/use-debounce';
import { formatAge } from '@/src/lib/formatters';

/**
 * Patient search/autocomplete — posts a debounced Inertia lookup and
 * calls onSelect(patient). Used by reception, appointments, billing.
 */
export function PatientSearch({ results = [], onSearch, onSelect, placeholder = 'Search by name, MRN or phone…' }) {
    const [query, setQuery] = useState('');
    const [open, setOpen] = useState(false);
    const debounced = useDebounce(query, 300);

    useEffect(() => {
        if (debounced.length >= 2) {
            onSearch?.(debounced);
            setOpen(true);
        } else {
            setOpen(false);
        }
    }, [debounced]);

    return (
        <div className="relative">
            <Search className="absolute left-2.5 top-2.5 h-4 w-4 text-muted-foreground" />
            <Input
                value={query}
                onChange={(e) => setQuery(e.target.value)}
                placeholder={placeholder}
                className="pl-8"
            />
            {open && results.length > 0 && (
                <ul className="absolute z-50 mt-1 w-full rounded-md border bg-popover shadow-md">
                    {results.map((p) => (
                        <li key={p.id}>
                            <button
                                type="button"
                                className="flex w-full flex-col px-3 py-2 text-left text-sm hover:bg-accent"
                                onClick={() => {
                                    onSelect?.(p);
                                    setOpen(false);
                                    setQuery(`${p.first_name} ${p.last_name}`);
                                }}
                            >
                                <span className="font-medium">
                                    {p.first_name} {p.last_name}
                                </span>
                                <span className="text-xs text-muted-foreground">
                                    {p.mrn} · {formatAge(p.date_of_birth)} · {p.phone}
                                </span>
                            </button>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}
