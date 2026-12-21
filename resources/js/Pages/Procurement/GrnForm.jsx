import { useMemo, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { ArrowLeft, PackageCheck } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { FormField } from '@/src/components/ui/forms';
import { Alert } from '@/src/components/ui/feedback';
import { formatNumber } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const inputClass = 'h-8 w-full rounded-md border border-input bg-white px-2 text-sm shadow-sm';

/** B10.3 — post a GRN against the order's open quantities. Each
 *  accepted line calls the locked receive path server-side: batch
 *  find-or-create, I-2 expiry check, ledger movement, I-10 register
 *  hook for controlled drugs. Rejected quantities need a reason. */
export default function GrnForm({ order, items }) {
    const [note, setNote] = useState('');
    const [errors, setErrors] = useState({});
    const [lines, setLines] = useState(() => items.map((i) => ({
        po_item_id: i.id, drug: i.drug, open: i.open,
        qty_received: i.open > 0 ? String(i.open) : '0',
        qty_rejected: '0', reject_reason: '',
        batch_no: '', expires_at: '', unit_cost: String(i.unit_price),
    })));

    const setLine = (i, patch) => setLines((ls) => ls.map((l, k) => (k === i ? { ...l, ...patch } : l)));

    const touched = useMemo(() => lines.filter((l) =>
        (parseFloat(l.qty_received) || 0) > 0 || (parseFloat(l.qty_rejected) || 0) > 0), [lines]);
    const valid = touched.length > 0 && touched.every((l) => {
        const rec = parseFloat(l.qty_received) || 0;
        const rej = parseFloat(l.qty_rejected) || 0;
        return rec <= l.open + 0.0005
            && (rec === 0 || l.batch_no.trim() !== '')
            && (rej === 0 || l.reject_reason.trim() !== '');
    });

    const submit = () => router.post(url(`procurement/orders/${order.id}/receive`), {
        note: note || null,
        lines: touched.map((l) => ({
            po_item_id: l.po_item_id,
            qty_received: parseFloat(l.qty_received) || 0,
            qty_rejected: parseFloat(l.qty_rejected) || 0,
            reject_reason: l.reject_reason || null,
            batch_no: l.batch_no || null,
            expires_at: l.expires_at || null,
            unit_cost: l.unit_cost === '' ? null : parseFloat(l.unit_cost),
        })),
    }, { onError: setErrors });

    return (
        <AppLayout
            title={`Receive — ${order.number}`}
            description="Post the goods received note; every accepted line lands in the stock ledger."
            breadcrumbs={[
                { label: 'Inventory' },
                { label: 'Purchase orders', href: url('procurement/orders') },
                { label: order.number, href: url(`procurement/orders/${order.id}`) },
                { label: 'Receive' },
            ]}
        >
            <div className="mb-4">
                <Button variant="ghost" size="sm" asChild>
                    <Link href={url(`procurement/orders/${order.id}`)}><ArrowLeft className="h-4 w-4" /> Back to order</Link>
                </Button>
            </div>

            {!order.receivable && (
                <Alert variant="warning" className="mb-4" title="Not receivable"
                    description={`This order is ${order.status} — only approved/sent orders receive goods.`} />
            )}
            {!order.assigned && (
                <Alert variant="destructive" className="mb-4" title="Not your store"
                    description="You aren't assigned to this order's store (I-9) — posting will be denied." />
            )}
            {errors.lines && <Alert variant="destructive" className="mb-4" title="Check the lines" description={errors.lines} />}
            {errors.store && <Alert variant="destructive" className="mb-4" title="Store" description={errors.store} />}

            <Section title={`Goods received — ${order.supplier}`}
                description="Defaults assume the full open quantity arrives in one batch — adjust per line.">
                <div className="overflow-x-auto">
                    <table className="w-full min-w-[900px] text-sm">
                        <thead>
                            <tr className="border-b text-left text-xs text-muted-foreground">
                                <th className="pb-2">Drug</th>
                                <th className="pb-2 text-right">Open</th>
                                <th className="pb-2 w-24">Qty received</th>
                                <th className="pb-2 w-28">Batch no</th>
                                <th className="pb-2 w-32">Expires</th>
                                <th className="pb-2 w-24">Unit cost</th>
                                <th className="pb-2 w-24">Qty rejected</th>
                                <th className="pb-2 w-44">Reject reason</th>
                            </tr>
                        </thead>
                        <tbody>
                            {lines.map((l, i) => (
                                <tr key={l.po_item_id} className="border-b last:border-0">
                                    <td className="py-2 pr-3">
                                        <div>{l.drug}</div>
                                        <Badge variant="outline" className="mt-0.5 text-[10px]">open {formatNumber(l.open)}</Badge>
                                    </td>
                                    <td className="py-2 text-right font-mono">{formatNumber(l.open)}</td>
                                    <td className="py-2 pr-2">
                                        <input type="number" min="0" step="any" value={l.qty_received}
                                            onChange={(e) => setLine(i, { qty_received: e.target.value })} className={inputClass} />
                                    </td>
                                    <td className="py-2 pr-2">
                                        <input value={l.batch_no} onChange={(e) => setLine(i, { batch_no: e.target.value })}
                                            placeholder="required" className={inputClass} />
                                    </td>
                                    <td className="py-2 pr-2">
                                        <input type="date" value={l.expires_at}
                                            onChange={(e) => setLine(i, { expires_at: e.target.value })} className={inputClass} />
                                    </td>
                                    <td className="py-2 pr-2">
                                        <input type="number" min="0" step="0.01" value={l.unit_cost}
                                            onChange={(e) => setLine(i, { unit_cost: e.target.value })} className={inputClass} />
                                    </td>
                                    <td className="py-2 pr-2">
                                        <input type="number" min="0" step="any" value={l.qty_rejected}
                                            onChange={(e) => setLine(i, { qty_rejected: e.target.value })} className={inputClass} />
                                    </td>
                                    <td className="py-2">
                                        <input value={l.reject_reason} onChange={(e) => setLine(i, { reject_reason: e.target.value })}
                                            placeholder="required if rejecting" className={inputClass} />
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>

                <div className="mt-4 flex items-center gap-3">
                    <FormField label="GRN note" className="flex-1">
                        <input value={note} onChange={(e) => setNote(e.target.value)}
                            placeholder="delivery note, vehicle, condition…" className={inputClass} />
                    </FormField>
                    <Button disabled={!valid || !order.receivable || !order.assigned} onClick={submit} className="mt-5">
                        <PackageCheck className="h-4 w-4" /> Post GRN
                    </Button>
                </div>
            </Section>
        </AppLayout>
    );
}
