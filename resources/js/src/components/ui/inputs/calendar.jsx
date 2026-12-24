import { cn } from '@/src/lib/utils';

export const DAY_HEADS = ['S', 'M', 'T', 'W', 'T', 'F', 'S'];
export const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June',
    'July', 'August', 'September', 'October', 'November', 'December'];

export const iso = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
export const parse = (s) => {
    if (!s) return null;
    const [y, m, d] = String(s).split('-').map(Number);
    if (!y) return null;
    return new Date(y, (m || 1) - 1, d || 1);
};
export const today0 = () => { const t = new Date(); t.setHours(0, 0, 0, 0); return t; };
export const monthStart = (d) => new Date(d.getFullYear(), d.getMonth(), 1);
export const addDays = (d, n) => { const x = new Date(d); x.setDate(x.getDate() + n); return x; };
export const addMonths = (d, n) => { const x = monthStart(d); x.setMonth(x.getMonth() + n); return x; };
export const addYears = (d, n) => { const x = new Date(d); x.setFullYear(x.getFullYear() + n); return x; };

export const YEARS = (() => {
    const y = today0().getFullYear();
    return Array.from({ length: 15 }, (_, i) => y - 10 + i);
})();

/** 42-cell Sunday-first grid covering the visible month. */
export const monthGrid = (m) => {
    const start = addDays(monthStart(m), -monthStart(m).getDay());
    return Array.from({ length: 42 }, (_, i) => addDays(start, i));
};

export function MonthCalendar({ label, month, onMonth, from, to, onPick, min, max }) {
    const cells = monthGrid(month);
    const f = parse(from); const t = parse(to);
    return (
        <div className="min-w-[224px]">
            <div className="mb-1 text-xs font-semibold">{label}</div>
            <div className="mb-1.5 flex gap-1.5">
                <select value={month.getMonth()} onChange={(e) => onMonth(new Date(month.getFullYear(), Number(e.target.value), 1))}
                    className="h-7 flex-1 rounded-md border border-input bg-white px-1.5 text-xs">
                    {MONTHS.map((m, i) => <option key={m} value={i}>{m}</option>)}
                </select>
                <select value={month.getFullYear()} onChange={(e) => onMonth(new Date(Number(e.target.value), month.getMonth(), 1))}
                    className="h-7 w-20 rounded-md border border-input bg-white px-1.5 text-xs">
                    {YEARS.map((y) => <option key={y} value={y}>{y}</option>)}
                </select>
            </div>
            <div className="grid grid-cols-7 text-center">
                {DAY_HEADS.map((d, i) => <div key={i} className="py-0.5 text-[10px] font-semibold text-muted-foreground">{d}</div>)}
                {cells.map((d) => {
                    const outside = d.getMonth() !== month.getMonth();
                    const out = (min && iso(d) < min) || (max && iso(d) > max);
                    const isEnd = (f && iso(d) === iso(f)) || (t && iso(d) === iso(t));
                    const inRange = f && t && d > f && d < t;
                    return (
                        <button key={iso(d)} type="button" disabled={out}
                            onClick={() => onPick(iso(d))}
                            className={cn('h-7 w-full text-xs transition-colors',
                                outside && 'text-muted-foreground/40',
                                out && 'cursor-not-allowed opacity-30',
                                inRange && 'bg-[#0d6b58]/10',
                                isEnd ? 'rounded bg-[#0d6b58] font-semibold text-white' : 'rounded hover:bg-accent')}>
                            {d.getDate()}
                        </button>
                    );
                })}
            </div>
        </div>
    );
}
