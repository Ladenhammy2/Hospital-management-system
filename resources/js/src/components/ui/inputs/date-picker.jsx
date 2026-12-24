import { useState } from 'react';
import { CalendarDays, ChevronDown, ChevronLeft, ChevronRight } from 'lucide-react';
import { formatDate } from '@/src/lib/formatters';
import { cn } from '@/src/lib/utils';
import { MONTHS, MonthCalendar, monthStart, parse, today0 } from './calendar';

/** Shared single-date picker — a trigger that opens the calendar panel.
 *  `value`/`onChange` use a Y-m-d string; onChange fires on day click
 *  ('' when cleared via `clearable`). */
export function DatePicker({ value = '', onChange, placeholder = 'Pick a date', className, clearable = false, disabled = false, min, max }) {
    const [open, setOpen] = useState(false);
    const [month, setMonth] = useState(monthStart(today0()));

    const openPanel = () => {
        setMonth(monthStart(parse(value) ?? today0()));
        setOpen(true);
    };

    return (
        <div className={cn('relative', className)}>
            <button type="button" onClick={openPanel} disabled={disabled}
                className={cn('flex h-9 w-full items-center justify-between gap-2 rounded-md border border-input bg-white px-3 text-sm shadow-sm transition-colors focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-50',
                    !value && 'text-muted-foreground')}>
                <span className="flex min-w-0 items-center gap-2">
                    <CalendarDays className="h-4 w-4 shrink-0 text-muted-foreground" />
                    <span className="truncate">{value ? formatDate(value) : placeholder}</span>
                </span>
                <ChevronDown className="h-4 w-4 shrink-0 text-muted-foreground" />
            </button>

            {open && (
                <>
                    <div className="fixed inset-0 z-40" onClick={() => setOpen(false)} />
                    <div className="absolute left-0 top-full z-50 mt-1 rounded-lg border bg-white p-3 shadow-lg">
                        <div className="mb-2 flex items-center gap-3">
                            <div className="w-56 rounded-md border border-input bg-muted/30 px-2.5 py-1.5 text-center text-sm">
                                {value ? formatDate(value) : '—'}
                            </div>
                            {clearable && value && (
                                <button type="button" onClick={() => { onChange?.(''); setOpen(false); }}
                                    className="ml-auto text-xs font-medium text-[#0d6b58] hover:underline">Clear</button>
                            )}
                        </div>
                        <MonthCalendar label="Date" month={month} onMonth={setMonth}
                            from={value} to={value} min={min} max={max}
                            onPick={(day) => { onChange?.(day); setOpen(false); }} />
                    </div>
                </>
            )}
        </div>
    );
}

/** Shared month picker — a trigger that opens a year + month-grid panel.
 *  `value`/`onChange` use a Y-m string; onChange fires on month click
 *  ('' when cleared via `clearable`). */
export function MonthPicker({ value = '', onChange, placeholder = 'Pick a month', className, clearable = false, disabled = false }) {
    const [open, setOpen] = useState(false);
    const selected = parse(value ? `${value}-01` : '');
    const [year, setYear] = useState(today0().getFullYear());

    const openPanel = () => {
        setYear((selected ?? today0()).getFullYear());
        setOpen(true);
    };

    return (
        <div className={cn('relative', className)}>
            <button type="button" onClick={openPanel} disabled={disabled}
                className={cn('flex h-9 w-full items-center justify-between gap-2 rounded-md border border-input bg-white px-3 text-sm shadow-sm transition-colors focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-50',
                    !value && 'text-muted-foreground')}>
                <span className="flex min-w-0 items-center gap-2">
                    <CalendarDays className="h-4 w-4 shrink-0 text-muted-foreground" />
                    <span className="truncate">
                        {selected ? `${MONTHS[selected.getMonth()]} ${selected.getFullYear()}` : placeholder}
                    </span>
                </span>
                <ChevronDown className="h-4 w-4 shrink-0 text-muted-foreground" />
            </button>

            {open && (
                <>
                    <div className="fixed inset-0 z-40" onClick={() => setOpen(false)} />
                    <div className="absolute left-0 top-full z-50 mt-1 w-64 rounded-lg border bg-white p-3 shadow-lg">
                        <div className="mb-2 flex items-center justify-between">
                            <button type="button" onClick={() => setYear((y) => y - 1)}
                                className="rounded p-1 text-muted-foreground hover:bg-accent"><ChevronLeft className="h-4 w-4" /></button>
                            <span className="text-sm font-semibold">{year}</span>
                            <button type="button" onClick={() => setYear((y) => y + 1)}
                                className="rounded p-1 text-muted-foreground hover:bg-accent"><ChevronRight className="h-4 w-4" /></button>
                        </div>
                        <div className="grid grid-cols-3 gap-1">
                            {MONTHS.map((m, i) => {
                                const ym = `${year}-${String(i + 1).padStart(2, '0')}`;
                                return (
                                    <button key={m} type="button"
                                        onClick={() => { onChange?.(ym); setOpen(false); }}
                                        className={cn('rounded px-2 py-1.5 text-xs transition-colors hover:bg-accent',
                                            value === ym && 'bg-[#0d6b58] font-semibold text-white hover:bg-[#0d6b58]')}>
                                        {m.slice(0, 3)}
                                    </button>
                                );
                            })}
                        </div>
                        {clearable && value && (
                            <button type="button" onClick={() => { onChange?.(''); setOpen(false); }}
                                className="mt-2 text-xs font-medium text-[#0d6b58] hover:underline">Clear</button>
                        )}
                    </div>
                </>
            )}
        </div>
    );
}
