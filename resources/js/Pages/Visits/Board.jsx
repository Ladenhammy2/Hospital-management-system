import { useEffect, useState } from 'react';
import { Link, usePage } from '@inertiajs/react';
import { ArrowLeft, Clock3 } from 'lucide-react';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

/** A single token tile on the board. */
function Tile({ label, tone }) {
    return (
        <div className={cn(
            'flex items-center justify-center rounded-2xl px-8 py-6 font-mono text-4xl font-bold tracking-wider md:text-5xl',
            tone,
        )}>
            {label}
        </div>
    );
}

function PointColumn({ point }) {
    const overflow = Math.max(0, point.waiting_count - point.up_next.length);

    return (
        <section className="flex flex-col rounded-2xl border border-slate-700 bg-slate-800/60 p-6">
            <h2 className="mb-5 text-center text-xl font-semibold uppercase tracking-widest text-slate-300">
                {point.label}
            </h2>

            <div className="mb-6">
                <div className="mb-2 text-xs font-semibold uppercase tracking-widest text-emerald-400">
                    Now serving
                </div>
                {point.serving.length === 0 ? (
                    <div className="rounded-2xl border border-dashed border-slate-600 px-6 py-8 text-center text-slate-500">
                        —
                    </div>
                ) : (
                    <div className="grid gap-3">
                        {point.serving.map((t) => (
                            <Tile key={t} label={t} tone="bg-emerald-500/15 text-emerald-300 ring-1 ring-emerald-500/40" />
                        ))}
                    </div>
                )}
            </div>

            <div className="mb-6">
                <div className="mb-2 text-xs font-semibold uppercase tracking-widest text-amber-400">
                    Please proceed
                </div>
                {point.called.length === 0 ? (
                    <div className="rounded-2xl border border-dashed border-slate-600 px-6 py-4 text-center text-slate-500">
                        —
                    </div>
                ) : (
                    <div className="grid gap-3">
                        {point.called.map((t) => (
                            <Tile key={t} label={t}
                                tone="animate-pulse bg-amber-400/20 text-amber-200 ring-2 ring-amber-400/60" />
                        ))}
                    </div>
                )}
            </div>

            <div className="mt-auto">
                <div className="mb-2 text-xs font-semibold uppercase tracking-widest text-slate-400">
                    Up next
                </div>
                {point.up_next.length === 0 ? (
                    <div className="text-sm text-slate-500">Queue clear</div>
                ) : (
                    <div className="flex flex-wrap gap-2">
                        {point.up_next.map((t) => (
                            <span key={t}
                                className="rounded-lg bg-slate-700/70 px-3 py-1.5 font-mono text-lg font-semibold text-slate-200">
                                {t}
                            </span>
                        ))}
                        {overflow > 0 && (
                            <span className="rounded-lg px-3 py-1.5 text-lg text-slate-400">
                                +{overflow} more
                            </span>
                        )}
                    </div>
                )}
            </div>
        </section>
    );
}

/** B3.3 — the waiting-room display: token numbers only, big type,
 *  no app chrome — built for a wall-mounted screen. Refreshes from
 *  the feed every 10 seconds; the clock ticks locally. */
export default function Board({ points: initialPoints, generated_at: generatedAt }) {
    const { tenant } = usePage().props;
    const [points, setPoints] = useState(initialPoints);
    const [lastUpdate, setLastUpdate] = useState(generatedAt);
    const [clock, setClock] = useState(generatedAt); // app time — ticks locally, resyncs each poll

    useEffect(() => {
        const tick = setInterval(() => {
            setClock((prev) => {
                const [h = 0, m = 0, s = 0] = String(prev).split(':').map(Number);
                const total = (h * 3600 + m * 60 + s + 1) % 86400;
                const pad = (n) => String(n).padStart(2, '0');
                return `${pad(Math.floor(total / 3600))}:${pad(Math.floor(total / 60) % 60)}:${pad(total % 60)}`;
            });
        }, 1000);
        const poll = setInterval(async () => {
            try {
                const res = await fetch(url('visits/board/feed'), {
                    headers: { Accept: 'application/json' },
                });
                if (res.ok) {
                    const json = await res.json();
                    setPoints(json.points);
                    setLastUpdate(json.generated_at);
                    setClock(json.generated_at);
                }
            } catch {
                // keep the last good frame — the board must never blank
            }
        }, 10000);

        return () => { clearInterval(tick); clearInterval(poll); };
    }, []);

    return (
        <div className="flex min-h-screen flex-col bg-slate-900 text-slate-100">
            <header className="flex items-center justify-between border-b border-slate-800 px-8 py-5">
                <div>
                    <div className="text-2xl font-bold tracking-wide">
                        {tenant?.branch?.name ?? tenant?.company?.name ?? 'Clinic'}
                    </div>
                    <div className="text-sm uppercase tracking-widest text-slate-400">
                        Queue status
                    </div>
                </div>
                <div className="flex items-center gap-6">
                    <div className="flex items-center gap-2 font-mono text-2xl text-slate-200">
                        <Clock3 className="h-6 w-6 text-slate-400" />
                        {clock}
                    </div>
                    <Link
                        href={url('visits/queue')}
                        className="flex items-center gap-1.5 rounded-md border border-slate-700 px-3 py-1.5 text-xs text-slate-400 transition-colors hover:bg-slate-800 hover:text-slate-200"
                    >
                        <ArrowLeft className="h-3.5 w-3.5" /> Exit board
                    </Link>
                </div>
            </header>

            <main className={cn(
                'grid flex-1 gap-6 p-8',
                points.length === 1 ? 'grid-cols-1' : 'grid-cols-1 lg:grid-cols-2',
            )}>
                {points.map((p) => (
                    <PointColumn key={p.key} point={p} />
                ))}
            </main>

            <footer className="border-t border-slate-800 px-8 py-3 text-center text-xs text-slate-500">
                Listen for your token number · last update {lastUpdate}
            </footer>
        </div>
    );
}
