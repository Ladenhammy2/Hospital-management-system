import { useState } from 'react';
import { CalendarDays, ChevronDown, ChevronsRight } from 'lucide-react';
import { formatDate } from '@/src/lib/formatters';
import { cn } from '@/src/lib/utils';
import {
    MonthCalendar, addDays, addMonths, addYears, iso, monthStart, parse, today0,
} from './calendar';

const PRESETS = [
    { key: 'today', label: 'Today', range: () => { const t = today0(); return [t, t]; } },
    { key: 'last3', label: 'Last 3 Days', range: () => [addDays(today0(), -2), today0()] },
    { key: 'last7', label: 'Last 7 Days', range: () => [addDays(today0(), -6), today0()] },
    { key: 'last30', label: 'Last 30 Days', range: () => [addDays(today0(), -29), today0()] },
    { key: 'last3m', label: 'Last 3 Months', range: () => [addMonths(today0(), -3), today0()] },
    { key: 'last6m', label: 'Last 6 Months', range: () => [addMonths(today0(), -6), today0()] },
    { key: 'last1y', label: 'Last 1 Year', range: () => [addYears(today0(), -1), today0()] },
];

/** Shared date-range filter — a trigger input that opens the preset +
 *  dual-calendar panel. `value`/`onChange` use Y-m-d strings; onChange
 *  only fires on Apply ({from:'',to:''} = cleared). */
export function DateRangePicker({ value = {}, onChange, placeholder = 'All dates', className }) {
    const [open, setOpen] = useState(false);
    const [draft, setDraft] = useState({ from: '', to: '' });
    const [fromMonth, setFromMonth] = useState(monthStart(today0()));
    const [toMonth, setToMonth] = useState(monthStart(addMonths(today0(), 1)));

    const openPanel = () => {
        const f = parse(value.from); const t = parse(value.to);
        setDraft({ from: value.from || '', to: value.to || '' });
        setFromMonth(monthStart(f ?? today0()));
        setToMonth(t ? monthStart(t) : monthStart(addMonths(f ?? today0(), 1)));
        setOpen(true);
    };

    const pick = (day) => setDraft((d) => {
        if (!d.from || d.to) return { from: day, to: '' };
        return day < d.from ? { from: day, to: d.from } : { ...d, to: day };
    });

    const presetKey = PRESETS.find((p) => {
        const [a, b] = p.range();
        return iso(a) === draft.from && iso(b) === draft.to;
    })?.key ?? 'custom';

    const rangeLabel = draft.from
        ? `${formatDate(draft.from)} – ${formatDate(draft.to || draft.from)}`
        : '—';
    const triggerLabel = value.from
        ? `${formatDate(value.from)} – ${formatDate(value.to || value.from)}`
        : placeholder;

    return (
        <div className={cn('relative', className)}>
            <button type="button" onClick={openPanel}
                className={cn('flex h-9 w-full items-center justify-between gap-2 rounded-md border border-input bg-white px-3 text-sm shadow-sm transition-colors focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring',
                    !value.from && 'text-muted-foreground')}>
                <span className="flex min-w-0 items-center gap-2">
                    <CalendarDays className="h-4 w-4 shrink-0 text-muted-foreground" />
                    <span className="truncate">{triggerLabel}</span>
                </span>
                <ChevronDown className="h-4 w-4 shrink-0 text-muted-foreground" />
            </button>

            {open && (
                <>
                    <div className="fixed inset-0 z-40" onClick={() => setOpen(false)} />
                    <div className="absolute left-0 top-full z-50 mt-1 flex overflow-hidden rounded-lg border bg-white shadow-lg">
                        {/* Preset rail. */}
                        <div className="w-36 shrink-0 border-r py-1">
                            <div className="flex items-center justify-between px-3 py-1.5 text-sm font-semibold">
                                Customised
                                {presetKey === 'custom' && <ChevronsRight className="h-3.5 w-3.5 text-[#0d6b58]" />}
                            </div>
                            {PRESETS.map((p) => (
                                <button key={p.key} type="button"
                                    onClick={() => { const [a, b] = p.range(); setDraft({ from: iso(a), to: iso(b) }); }}
                                    className={cn('block w-full px-3 py-1.5 text-left text-sm hover:bg-accent',
                                        presetKey === p.key && 'bg-[#0d6b58]/10 font-medium text-[#0d6b58]')}>
                                    {p.label}
                                </button>
                            ))}
                        </div>

                        {/* Calendars + actions. */}
                        <div className="p-3">
                            <div className="mb-2 flex items-center gap-3">
                                <div className="w-64 rounded-md border border-input bg-muted/30 px-2.5 py-1.5 text-center text-sm">{rangeLabel}</div>
                                <button type="button" onClick={() => setDraft({ from: '', to: '' })}
                                    className="ml-auto text-xs font-medium text-[#0d6b58] hover:underline">Clear filters</button>
                                <button type="button" onClick={() => setOpen(false)}
                                    className="text-xs font-medium text-[#0d6b58] hover:underline">Cancel</button>
                                <button type="button" onClick={() => { onChange?.(draft); setOpen(false); }}
                                    className="rounded-md bg-[#0d6b58] px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-[#0d6b58]/90">Apply</button>
                            </div>
                            <div className="flex gap-4">
                                <MonthCalendar label="From" month={fromMonth} onMonth={setFromMonth}
                                    from={draft.from} to={draft.to} onPick={pick} />
                                <MonthCalendar label="To" month={toMonth} onMonth={setToMonth}
                                    from={draft.from} to={draft.to} onPick={pick} />
                            </div>
                        </div>
                    </div>
                </>
            )}
        </div>
    );
}
