import { useMemo, useState } from 'react';
import { Combobox, ComboboxButton, ComboboxInput, ComboboxOption, ComboboxOptions } from '@headlessui/react';
import { Check, ChevronDown, Search } from 'lucide-react';
import { cn } from '@/src/lib/utils';

const toOption = (o) =>
    Array.isArray(o)
        ? { value: o[0], label: String(o[1]), disabled: !!o[2] }
        : typeof o === 'object' && o !== null
            ? {
                value: o.value ?? o.id,
                label: String(o.label ?? o.name ?? o.value ?? o.id),
                disabled: !!o.disabled,
            }
            : { value: o, label: String(o) };

/**
 * Shared searchable dropdown — the replacement for every native <select>
 * in forms and dialogs. Renders as the standard h-9 field; opening it
 * shows a search box that filters the option list. Options may be
 * {value,label}, {id,name}, [value,label] tuples, or plain primitives.
 * An option's `disabled` flag (or a third tuple element) makes it
 * unselectable, like a disabled <option>.
 * `placeholder` also becomes the clear/empty option, like <option value="">.
 */
export function SearchableSelect({
    value,
    onChange,
    options = [],
    placeholder = '—',
    searchPlaceholder = 'Search…',
    emptyText = 'No matches.',
    disabled = false,
    className,
    optionsClassName,
}) {
    const opts = useMemo(() => options.map(toOption), [options]);
    const [query, setQuery] = useState('');

    const selected = opts.find((o) => String(o.value) === String(value ?? '')) ?? null;
    const filtered = query === ''
        ? opts
        : opts.filter((o) => o.label.toLowerCase().includes(query.toLowerCase()));

    return (
        <Combobox
            value={selected}
            onChange={(opt) => onChange(opt?.value ?? '')}
            by={(a, b) => String(a?.value) === String(b?.value)}
            disabled={disabled}
        >
            <div className="relative">
                <ComboboxButton
                    className={cn(
                        'flex h-9 w-full items-center justify-between gap-2 rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-sm transition-colors focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-50',
                        className
                    )}
                >
                    <span className={cn('truncate', !selected && 'text-muted-foreground')}>
                        {selected?.label ?? placeholder}
                    </span>
                    <ChevronDown className="h-4 w-4 shrink-0 text-muted-foreground" />
                </ComboboxButton>

                <ComboboxOptions
                    modal={false}
                    className={cn(
                        'absolute left-0 right-0 top-full z-50 mt-1 max-h-60 overflow-y-auto rounded-md border bg-white p-1 shadow-md empty:hidden',
                        optionsClassName
                    )}
                >
                    <div className="sticky top-0 mb-1 flex items-center gap-2 border-b bg-white px-2 pb-1.5 pt-0.5">
                        <Search className="h-3.5 w-3.5 shrink-0 text-muted-foreground" />
                        <ComboboxInput
                            autoFocus
                            placeholder={searchPlaceholder}
                            onChange={(e) => setQuery(e.target.value)}
                            onKeyDown={(e) => e.key === 'Escape' && setQuery('')}
                            className="h-7 w-full bg-transparent text-sm focus:outline-none"
                        />
                    </div>
                    <div>
                        <ComboboxOption
                            value={null}
                            className="cursor-pointer select-none rounded px-2 py-1.5 text-sm text-muted-foreground data-[focus]:bg-[#0d6b58]/10 data-[focus]:text-foreground"
                        >
                            {placeholder}
                        </ComboboxOption>
                        {filtered.map((o) => (
                            <ComboboxOption
                                key={String(o.value)}
                                value={o}
                                disabled={o.disabled}
                                className="group flex cursor-pointer select-none items-center justify-between gap-2 rounded px-2 py-1.5 text-sm data-[disabled]:cursor-not-allowed data-[disabled]:opacity-50 data-[focus]:bg-[#0d6b58]/10"
                            >
                                <span className="truncate">{o.label}</span>
                                <Check className="h-3.5 w-3.5 shrink-0 text-[#0d6b58] opacity-0 group-data-[selected]:opacity-100" />
                            </ComboboxOption>
                        ))}
                        {filtered.length === 0 && (
                            <p className="px-2 py-3 text-center text-xs text-muted-foreground">{emptyText}</p>
                        )}
                    </div>
                </ComboboxOptions>
            </div>
        </Combobox>
    );
}
