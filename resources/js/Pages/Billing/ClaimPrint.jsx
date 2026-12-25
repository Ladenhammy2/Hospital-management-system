import { useEffect } from 'react';
import { PrintFootnote, PrintLetterhead } from '@/src/components/printing/print-furniture';
import { formatCurrency, formatDate, formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

/** B11.2 — the printable claim paper handed to the insurer: header,
 *  member/coverage block, the bill set, totals, and the stamped
 *  lifecycle. Auto-prints on load; lives outside AppLayout. */
export default function ClaimPrint({ claim, invoices, remittances, events, template }) {
    useEffect(() => {
        const t = setTimeout(() => window.print(), 400);
        return () => clearTimeout(t);
    }, []);

    const outstanding = Math.max(0, claim.amount - claim.paid);
    const postedRemittances = remittances.filter((r) => r.status === 'posted');

    return (
        <div className="min-h-screen bg-white p-8 font-sans text-sm text-black print:p-4">
            <PrintLetterhead template={template} />

            {/* header */}
            <div className="mb-6 flex items-start justify-between border-b-2 border-black pb-4">
                <div>
                    <h1 className="text-xl font-bold">Insurance Claim</h1>
                    <p className="mt-1 font-mono text-base">{claim.number}</p>
                    <p className="text-xs">Attempt #{claim.attempt} · prepared {formatDateTime(claim.created_at)}</p>
                </div>
                <div className="text-right">
                    <p className="text-2xl font-bold uppercase tracking-wide">{claim.status.replace('_', ' ')}</p>
                    {claim.exceeds_limit && <p className="text-xs font-semibold">OVER COVERAGE LIMIT — ADVISORY</p>}
                </div>
            </div>

            {/* payer + patient */}
            <div className="mb-6 grid grid-cols-2 gap-6">
                <table className="w-full text-sm">
                    <tbody>
                        <tr><td className="w-28 py-0.5 font-semibold">Insurer / sponsor</td><td>{claim.sponsor}</td></tr>
                        <tr><td className="py-0.5 font-semibold">Member no.</td><td className="font-mono">{claim.coverage?.member_no ?? '—'}</td></tr>
                        <tr><td className="py-0.5 font-semibold">Policy no.</td><td className="font-mono">{claim.coverage?.policy_no ?? '—'}</td></tr>
                        <tr><td className="py-0.5 font-semibold">Coverage limit</td><td>{claim.coverage?.limit != null ? formatCurrency(claim.coverage.limit) : '—'}</td></tr>
                        <tr><td className="py-0.5 font-semibold">Pre-auth</td><td className="font-mono">
                            {claim.preauth
                                ? `${claim.preauth.number} (${claim.preauth.status}${claim.preauth.approved != null ? `, ${formatCurrency(claim.preauth.approved)}` : ''}${claim.preauth.valid_to ? `, to ${formatDate(claim.preauth.valid_to)}` : ''})`
                                : '—'}
                        </td></tr>
                    </tbody>
                </table>
                <table className="w-full text-sm">
                    <tbody>
                        <tr><td className="w-28 py-0.5 font-semibold">Patient</td><td>{claim.patient?.name}</td></tr>
                        <tr><td className="py-0.5 font-semibold">MRN</td><td className="font-mono">{claim.patient?.mrn ?? '—'}</td></tr>
                        <tr><td className="py-0.5 font-semibold">Phone</td><td>{claim.patient?.phone ?? '—'}</td></tr>
                        <tr><td className="py-0.5 font-semibold">Prepared by</td><td>{claim.prepared_by}</td></tr>
                        <tr><td className="py-0.5 font-semibold">Submitted</td><td>{claim.submitted_at ? `${formatDateTime(claim.submitted_at)} by ${claim.submitted_by}` : '—'}</td></tr>
                    </tbody>
                </table>
            </div>

            {/* bill set */}
            <h2 className="mb-2 text-sm font-bold uppercase">Bills covered by this claim</h2>
            <table className="mb-6 w-full border-collapse text-sm">
                <thead>
                    <tr className="border-b border-black text-left">
                        <th className="py-1 pr-4">Invoice</th>
                        <th className="py-1 pr-4">Source</th>
                        <th className="py-1 pr-4">Raised</th>
                        <th className="py-1 pr-4 text-right">Total</th>
                        <th className="py-1 pr-4 text-right">Settled</th>
                        <th className="py-1">Status</th>
                    </tr>
                </thead>
                <tbody>
                    {invoices.map((i) => (
                        <tr key={i.id} className="border-b border-gray-300">
                            <td className="py-1 pr-4 font-mono">{i.number}</td>
                            <td className="py-1 pr-4 capitalize">{i.source}</td>
                            <td className="py-1 pr-4">{formatDate(i.raised_at)}</td>
                            <td className="py-1 pr-4 text-right">{formatCurrency(i.total)}</td>
                            <td className="py-1 pr-4 text-right">{formatCurrency(i.paid)}</td>
                            <td className="py-1">{i.status.replace('_', ' ')}</td>
                        </tr>
                    ))}
                </tbody>
                <tfoot>
                    <tr className="border-t-2 border-black font-bold">
                        <td className="py-1 pr-4" colSpan={3}>Claim total</td>
                        <td className="py-1 pr-4 text-right">{formatCurrency(claim.amount)}</td>
                        <td className="py-1 pr-4 text-right">{formatCurrency(claim.paid)}</td>
                        <td />
                    </tr>
                    <tr className="font-bold">
                        <td className="py-1 pr-4" colSpan={3}>Outstanding</td>
                        <td className="py-1 pr-4 text-right">{formatCurrency(outstanding)}</td>
                        <td colSpan={2} />
                    </tr>
                </tfoot>
            </table>

            {/* remittances */}
            {postedRemittances.length > 0 && (
                <>
                    <h2 className="mb-2 text-sm font-bold uppercase">Remittances received</h2>
                    <table className="mb-6 w-full border-collapse text-sm">
                        <thead>
                            <tr className="border-b border-black text-left">
                                <th className="py-1 pr-4">Remittance</th>
                                <th className="py-1 pr-4">Method</th>
                                <th className="py-1 pr-4">Reference</th>
                                <th className="py-1 pr-4">Received</th>
                                <th className="py-1 pr-4 text-right">Amount</th>
                            </tr>
                        </thead>
                        <tbody>
                            {postedRemittances.map((r) => (
                                <tr key={r.id} className="border-b border-gray-300">
                                    <td className="py-1 pr-4 font-mono">{r.number}</td>
                                    <td className="py-1 pr-4 capitalize">{r.method}</td>
                                    <td className="py-1 pr-4">{r.reference ?? '—'}</td>
                                    <td className="py-1 pr-4">{formatDateTime(r.received_at)}</td>
                                    <td className="py-1 pr-4 text-right">{formatCurrency(r.amount)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </>
            )}

            {/* lifecycle stamps */}
            <h2 className="mb-2 text-sm font-bold uppercase">Claim history</h2>
            <table className="mb-6 w-full border-collapse text-xs">
                <tbody>
                    {events.map((e, i) => (
                        <tr key={i} className="border-b border-gray-200">
                            <td className="w-40 py-1 pr-4">{formatDateTime(e.at)}</td>
                            <td className="w-28 py-1 pr-4 font-semibold uppercase">{e.event}</td>
                            <td className="py-1 pr-4">{e.note ?? '—'}</td>
                            <td className="w-32 py-1">{e.by ?? 'system'}</td>
                        </tr>
                    ))}
                </tbody>
            </table>

            {(claim.status === 'rejected' || claim.status === 'cancelled' || claim.status === 'queried') && (
                <div className="mb-6 border border-black p-3 text-sm">
                    {claim.status === 'queried' && <><strong>Insurer query ({formatDateTime(claim.queried_at)}):</strong> {claim.query_note}</>}
                    {claim.status === 'rejected' && <><strong>Rejected ({formatDateTime(claim.rejected_at)}):</strong> {claim.rejection_reason}{claim.rejection_ref ? ` — ref ${claim.rejection_ref}` : ''}</>}
                    {claim.status === 'cancelled' && <><strong>Cancelled ({formatDateTime(claim.cancelled_at)}):</strong> {claim.cancel_reason}</>}
                </div>
            )}

            {/* signatures */}
            <div className="mt-12 grid grid-cols-3 gap-8 text-xs">
                <div className="border-t border-black pt-2">Prepared by</div>
                <div className="border-t border-black pt-2">Reviewed by</div>
                <div className="border-t border-black pt-2">Insurer acknowledgement</div>
            </div>

            <p className="mt-8 text-center text-xs text-gray-500">
                {claim.number} — printed {formatDateTime(new Date().toISOString())}
            </p>

            <PrintFootnote template={template} />
        </div>
    );
}
