import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import {
    ArrowLeft, BadgePercent, Ban, CheckCircle2, FileText, HandCoins,
    Plus, Send, ShieldCheck, Wallet,
} from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { Input, Textarea } from '@/src/components/ui/inputs';
import {
    Dialog, DialogContent, DialogDescription, DialogFooter,
    DialogHeader, DialogTitle,
} from '@/src/components/ui/dialogs';
import { FormField } from '@/src/components/ui/forms';
import { Alert } from '@/src/components/ui/feedback';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDate, formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';


const statusVariant = { unpaid: 'warning', part_paid: 'info', paid: 'success', cancelled: 'destructive' };
const discountVariant = { pending: 'warning', approved: 'success', rejected: 'destructive', reversed: 'destructive' };

/** B9.1 — the billing document: lines, discounts (B9.6), payer
 *  assignment (B9.5), claim prep (B9.4), deposit applications (B9.11),
 *  receipts. Collection itself stays on the cashier desk (B9.3) — the
 *  collect button deep-links there. F-1: nothing here mutates a posted
 *  line; every verb writes a ledger row. */
export default function InvoiceShow({ invoice, items, discounts, claim, payments, applications, coverages, deposits, serviceOptions, packageOptions = [], discountReasons = [], waiverReasons = [], preauth }) {
    const { can, user } = usePermissions();
    const [addLineOpen, setAddLineOpen] = useState(false);
    const [lineForm, setLineForm] = useState({ service_item_id: '', package_id: '', description: '', unit_price: '', quantity: '1', reason: '' });
    const [discountOpen, setDiscountOpen] = useState(false);
    const [discountForm, setDiscountForm] = useState({ kind: 'discount', mode: 'percent', value: '', reason: '' });
    const [decision, setDecision] = useState(null); // { discount, action }
    const [decisionNote, setDecisionNote] = useState('');
    const [payerOpen, setPayerOpen] = useState(false);
    const [payerPick, setPayerPick] = useState('');
    const [claimOpen, setClaimOpen] = useState(false);
    const [claimNotes, setClaimNotes] = useState('');
    const [depositForm, setDepositForm] = useState(null); // { id, number, remaining } + amount
    const [cancelOpen, setCancelOpen] = useState(false);
    const [cancelReason, setCancelReason] = useState('');

    const openBill = ['unpaid', 'part_paid'].includes(invoice.status);
    const untouched = invoice.paid <= 0.005 && !invoice.cancelled && !claim;
    const sponsorBilled = invoice.payer === 'sponsor';

    const post = (path, data, onSuccess) =>
        router.post(url(path), data, { preserveScroll: true, onSuccess });

    const submitLine = () => post(`billing/invoices/${invoice.id}/lines`, {
        service_item_id: lineForm.service_item_id || null,
        package_id: lineForm.package_id || null,
        description: lineForm.description.trim() || null,
        unit_price: lineForm.unit_price === '' ? null : parseFloat(lineForm.unit_price),
        quantity: parseFloat(lineForm.quantity),
        reason: lineForm.reason.trim(),
    }, () => { setAddLineOpen(false); setLineForm({ service_item_id: '', package_id: '', description: '', unit_price: '', quantity: '1', reason: '' }); });

    const submitDiscount = () => post(`billing/invoices/${invoice.id}/discounts`, {
        kind: discountForm.kind, mode: discountForm.mode,
        value: parseFloat(discountForm.value), reason: discountForm.reason.trim(),
    }, () => { setDiscountOpen(false); setDiscountForm({ kind: 'discount', mode: 'percent', value: '', reason: '' }); });

    const submitDecision = () => post(`billing/discounts/${decision.discount.id}/${decision.action}`,
        { note: decisionNote.trim() || null },
        () => { setDecision(null); setDecisionNote(''); });

    const submitPayer = () => post(`billing/invoices/${invoice.id}/payer`, {
        payer: payerPick === 'patient' ? 'patient' : 'sponsor',
        patient_sponsor_id: payerPick === 'patient' ? null : parseInt(payerPick, 10),
    }, () => setPayerOpen(false));

    const submitClaim = () => post(`billing/invoices/${invoice.id}/claim`,
        { notes: claimNotes.trim() || null }, () => setClaimOpen(false));

    const submitClaimSubmit = () => post(`billing/claims/${claim.id}/submit`, {});

    const submitDepositApply = () => post(`billing/deposits/${depositForm.id}/apply`, {
        invoice_id: invoice.id, amount: parseFloat(depositForm.amount),
    }, () => setDepositForm(null));

    const submitCancel = () => router.post(url(`billing/invoices/${invoice.id}/cancel`),
        { reason: cancelReason.trim() });

    return (
        <AppLayout
            title={`Invoice ${invoice.number}`}
            description="The billing document — lines, payer, discounts, claim and receipts (F-1 ledger)."
            breadcrumbs={[{ label: 'Billing' }, { label: 'Invoices', href: url('billing/invoices') }, { label: invoice.number }]}
        >
            <div className="mb-4">
                <Button variant="ghost" size="sm" asChild>
                    <Link href={url('billing/invoices')}><ArrowLeft className="h-4 w-4" /> Back to invoices</Link>
                </Button>
            </div>

            {/* C-1 — patient identity above the money */}
            <div className="mb-4 rounded-lg border bg-muted/30 p-4">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <div className="text-lg font-semibold">
                            {invoice.patient?.name ?? 'Walk-in sale'}
                        </div>
                        <div className="text-sm text-muted-foreground">
                            {invoice.patient?.mrn && <span className="font-mono">{invoice.patient.mrn}</span>}
                            {invoice.patient?.age && <span className="ml-3">{invoice.patient.age}</span>}
                            {invoice.patient?.sex && <span className="ml-3">{invoice.patient.sex}</span>}
                        </div>
                    </div>
                    <div className="text-right text-sm">
                        <div>Invoice <span className="font-mono font-semibold">{invoice.number}</span>
                            {invoice.visit && <span className="ml-2 text-muted-foreground">· {invoice.visit}</span>}
                        </div>
                        <div className="text-muted-foreground">{formatDateTime(invoice.raised_at)} · <span className="capitalize">{invoice.source}</span></div>
                        <div className="mt-1 flex items-center justify-end gap-2">
                            {sponsorBilled
                                ? <Badge variant="info">sponsor — {invoice.coverage?.sponsor}</Badge>
                                : <Badge variant="outline">patient pays</Badge>}
                            {invoice.collect_at_till && <Badge variant="warning">released to till</Badge>}
                            <Badge variant={statusVariant[invoice.status] ?? 'outline'}>{invoice.status.replace('_', ' ')}</Badge>
                        </div>
                    </div>
                </div>
            </div>

            {sponsorBilled && (
                <Alert variant="info" className="mb-4" title="Sponsor-billed"
                    description="This invoice claims through insurance (B9.4) — the till refuses payments on it. Assign back to the patient if the sponsor declines." />
            )}

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <div className="lg:col-span-2 space-y-4">
                    <Section title="Charge lines" description="Negative rows are approved discounts — the ledger never edits a posted line (F-1/F-10).">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b text-left text-xs text-muted-foreground">
                                    <th className="py-2 pr-2">Description</th>
                                    <th className="py-2 pr-2">Source</th>
                                    <th className="py-2 pr-2 text-right">Qty</th>
                                    <th className="py-2 pr-2 text-right">Unit price</th>
                                    <th className="py-2 text-right">Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                {items.map((i) => (
                                    <tr key={i.id} className={cn('border-b last:border-0', i.total < 0 && 'text-red-700')}>
                                        <td className="py-2 pr-2">
                                            {i.description}
                                            {i.billing_tag && <Badge variant="outline" className="ml-2 text-[10px]">{i.billing_tag}</Badge>}
                                            {i.price_unresolved && <Badge variant="warning" className="ml-2 text-[10px]">price unresolved</Badge>}
                                        </td>
                                        <td className="py-2 pr-2 text-xs text-muted-foreground capitalize">{i.source?.replace('_', ' ') ?? 'manual'}</td>
                                        <td className="py-2 pr-2 text-right">{i.quantity}</td>
                                        <td className="py-2 pr-2 text-right"><MoneyDisplay amount={i.unit_price} /></td>
                                        <td className="py-2 text-right font-medium"><MoneyDisplay amount={i.total} /></td>
                                    </tr>
                                ))}
                            </tbody>
                            <tfoot>
                                <tr className="border-t">
                                    <td colSpan={4} className="py-2 pr-2 text-right text-sm text-muted-foreground">Invoice total</td>
                                    <td className="py-2 text-right font-semibold"><MoneyDisplay amount={invoice.total} /></td>
                                </tr>
                                <tr>
                                    <td colSpan={4} className="py-1 pr-2 text-right text-sm text-muted-foreground">Paid to date</td>
                                    <td className="py-1 text-right"><MoneyDisplay amount={invoice.paid} /></td>
                                </tr>
                                <tr>
                                    <td colSpan={4} className="py-1 pr-2 text-right text-sm font-medium">Balance due</td>
                                    <td className="py-1 text-right text-lg font-bold text-amber-700"><MoneyDisplay amount={invoice.due} /></td>
                                </tr>
                            </tfoot>
                        </table>
                        {can('B9.1.edit') && openBill && (
                            <div className="mt-3 flex justify-end">
                                <Button size="sm" variant="outline" onClick={() => setAddLineOpen(true)}>
                                    <Plus className="h-4 w-4" /> Add line
                                </Button>
                            </div>
                        )}
                    </Section>

                    {discounts.length > 0 && (
                        <Section title="Discounts & waivers" description="B9.6 — a second user approves; approval posts a negative line.">
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="border-b text-left text-xs text-muted-foreground">
                                        <th className="py-2 pr-2">Kind</th>
                                        <th className="py-2 pr-2">Value</th>
                                        <th className="py-2 pr-2">Reason</th>
                                        <th className="py-2 pr-2">Requested by</th>
                                        <th className="py-2">Status</th>
                                        <th className="py-2" />
                                    </tr>
                                </thead>
                                <tbody>
                                    {discounts.map((d) => (
                                        <tr key={d.id} className="border-b last:border-0">
                                            <td className="py-2 pr-2 capitalize">{d.kind}</td>
                                            <td className="py-2 pr-2">
                                                {d.mode === 'percent' ? `${d.value}%` : <MoneyDisplay amount={d.value} />}
                                                {d.status === 'approved' && d.amount > 0 && (
                                                    <span className="ml-1 text-xs text-muted-foreground">(<MoneyDisplay amount={d.amount} />)</span>
                                                )}
                                            </td>
                                            <td className="py-2 pr-2 text-xs" title={d.reason}>{d.reason}</td>
                                            <td className="py-2 pr-2 text-xs">{d.requested_by}</td>
                                            <td className="py-2">
                                                <Badge variant={discountVariant[d.status] ?? 'outline'}
                                                    title={d.decision_note ?? undefined}>{d.status}</Badge>
                                            </td>
                                            <td className="py-2">
                                                {can('B9.6.approve') && d.status === 'pending' && d.requested_by_id !== user?.id && (
                                                    <div className="flex justify-end gap-1">
                                                        <Button size="sm" variant="ghost" title="Approve"
                                                            onClick={() => setDecision({ discount: d, action: 'approve' })}>
                                                            <CheckCircle2 className="h-4 w-4 text-emerald-600" />
                                                        </Button>
                                                        <Button size="sm" variant="ghost" title="Reject"
                                                            onClick={() => setDecision({ discount: d, action: 'reject' })}>
                                                            <Ban className="h-4 w-4 text-red-600" />
                                                        </Button>
                                                    </div>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </Section>
                    )}

                    <Section title="Receipts" description="Payments are F-1 ledger entries — reversal happens at the cashier desk.">
                        {payments.length === 0 ? (
                            <p className="text-sm text-muted-foreground">No receipts yet.</p>
                        ) : (
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="border-b text-left text-xs text-muted-foreground">
                                        <th className="py-2 pr-2">Receipt</th>
                                        <th className="py-2 pr-2">Method</th>
                                        <th className="py-2 pr-2 text-right">Amount</th>
                                        <th className="py-2 pr-2">Received by</th>
                                        <th className="py-2 pr-2">At</th>
                                        <th className="py-2">Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {payments.map((p) => (
                                        <tr key={p.id} className={cn('border-b last:border-0', p.status === 'reversed' && 'opacity-60')}>
                                            <td className="py-2 pr-2 font-mono text-xs">{p.receipt}</td>
                                            <td className="py-2 pr-2 capitalize">
                                                {p.method}
                                                {p.reference && <span className="ml-1 text-xs text-muted-foreground">({p.reference})</span>}
                                            </td>
                                            <td className="py-2 pr-2 text-right font-medium"><MoneyDisplay amount={p.amount} /></td>
                                            <td className="py-2 pr-2">{p.received_by}</td>
                                            <td className="py-2 pr-2 text-xs">{formatDateTime(p.received_at)}</td>
                                            <td className="py-2">
                                                {p.status === 'reversed'
                                                    ? <Badge variant="destructive">reversed</Badge>
                                                    : <Badge variant="success">posted</Badge>}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        )}
                        {applications.length > 0 && (
                            <div className="mt-3 border-t pt-3">
                                <p className="mb-2 text-xs font-medium text-muted-foreground">Deposit applications (B9.11)</p>
                                {applications.map((a) => (
                                    <div key={a.id} className="flex justify-between text-sm">
                                        <span className="font-mono text-xs">{a.deposit}</span>
                                        <span><MoneyDisplay amount={a.amount} /> · {formatDateTime(a.applied_at)}</span>
                                    </div>
                                ))}
                            </div>
                        )}
                    </Section>
                </div>

                <div className="space-y-4">
                    {/* Collect — deep-link to the cashier desk */}
                    {invoice.due > 0 && !sponsorBilled && invoice.status !== 'cancelled' && can('B9.3.view') && (
                        <Section title="Collection" description="The till collects — cashier desk (B9.3).">
                            <Button className="w-full" asChild>
                                <Link href={url(`payments/invoices/${invoice.id}`)}>
                                    <HandCoins className="h-4 w-4" /> Collect at cashier
                                </Link>
                            </Button>
                        </Section>
                    )}

                    {/* B9.5 — payer assignment */}
                    {can('B9.5.edit') && untouched && invoice.status !== 'cancelled' && (
                        <Section title="Payer (B9.5)" description="Credit billing — point the bill at the patient's in-force sponsor coverage.">
                            {sponsorBilled ? (
                                <div className="space-y-2">
                                    <p className="text-sm">Billed to <span className="font-medium">{invoice.coverage?.sponsor}</span>
                                        {invoice.coverage?.membership && <span className="ml-2 font-mono text-xs">· {invoice.coverage.membership}</span>}
                                    </p>
                                    <Button size="sm" variant="outline" className="w-full"
                                        onClick={() => { setPayerPick('patient'); setPayerOpen(true); }}>
                                        Return to patient
                                    </Button>
                                </div>
                            ) : coverages.length > 0 ? (
                                <div className="space-y-2">
                                    <Button size="sm" variant="outline" className="w-full"
                                        onClick={() => { setPayerPick(String(coverages[0].id)); setPayerOpen(true); }}>
                                        <ShieldCheck className="h-4 w-4" /> Bill sponsor
                                    </Button>
                                    {/* B9.12 — a covered patient's bill is hidden from the till by
                                        default; this is the deliberate release that lets it collect. */}
                                    <Button size="sm" variant="ghost" className="w-full"
                                        onClick={() => { setPayerPick('patient'); setPayerOpen(true); }}>
                                        Release to till — patient pays
                                    </Button>
                                </div>
                            ) : (
                                <p className="text-xs text-muted-foreground">No in-force sponsor coverage on this patient.</p>
                            )}
                        </Section>
                    )}

                    {/* B9.6 — discount request */}
                    {can('B9.6.create') && openBill && (
                        <Section title="Discount / waiver (B9.6)" description="Request posts pending; a second user approves (Z-4).">
                            <Button size="sm" variant="outline" className="w-full" onClick={() => setDiscountOpen(true)}>
                                <BadgePercent className="h-4 w-4" /> Request discount
                            </Button>
                        </Section>
                    )}

                    {/* B9.4 — claim */}
                    {(sponsorBilled || claim) && invoice.status !== 'cancelled' && (
                        <Section title="Insurance claim (B9.4)" description="The paper the sponsor settles — B11 owns the lifecycle after submit.">
                            {/* B11.1 — armed sponsor: show the covering pre-auth before submitting */}
                            {preauth?.required && (
                                <div className={cn('mb-2 rounded-md border px-3 py-2 text-xs',
                                    preauth.number
                                        ? 'border-emerald-200 bg-emerald-50 text-emerald-800'
                                        : 'border-amber-200 bg-amber-50 text-amber-800')}>
                                    {preauth.number ? (
                                        <>Pre-auth <span className="font-mono">{preauth.number}</span> covers this bill
                                            {preauth.remaining != null && <> — <MoneyDisplay amount={preauth.remaining} /> headroom</>}
                                            {preauth.valid_to && <> until {formatDate(preauth.valid_to)}</>}.</>
                                    ) : (
                                        'This sponsor requires pre-authorization and no approved pre-auth covers this bill — claim submission will be refused (B11.1).'
                                    )}
                                </div>
                            )}
                            {claim ? (
                                <div className="space-y-2 text-sm">
                                    <div className="flex justify-between">
                                        <span className="font-mono">{claim.number}</span>
                                        <Badge variant={claim.status === 'submitted' ? 'info' : 'secondary'}>{claim.status}</Badge>
                                    </div>
                                    <div className="flex justify-between text-xs text-muted-foreground">
                                        <span>Amount</span><MoneyDisplay amount={claim.amount} />
                                    </div>
                                    <div className="text-xs text-muted-foreground">
                                        Prepared by {claim.prepared_by}
                                        {claim.submitted_at && <> · submitted {formatDateTime(claim.submitted_at)} by {claim.submitted_by}</>}
                                    </div>
                                    {can('B9.4.edit') && claim.status === 'draft' && (
                                        <Button size="sm" className="w-full" onClick={submitClaimSubmit}>
                                            <Send className="h-4 w-4" /> Submit claim
                                        </Button>
                                    )}
                                </div>
                            ) : can('B9.4.create') && sponsorBilled ? (
                                <Button size="sm" variant="outline" className="w-full" onClick={() => setClaimOpen(true)}>
                                    <FileText className="h-4 w-4" /> Prepare claim
                                </Button>
                            ) : null}
                        </Section>
                    )}

                    {/* B9.11 — deposit applications */}
                    {can('B9.11.edit') && openBill && !sponsorBilled && deposits.length > 0 && invoice.due > 0 && (
                        <Section title="Deposits (B9.11)" description="Advance money on account — applies as a 'deposit' receipt.">
                            <div className="space-y-2">
                                {deposits.map((d) => (
                                    <div key={d.id} className="flex items-center justify-between rounded-md border px-3 py-2 text-sm">
                                        <div>
                                            <span className="font-mono text-xs">{d.number}</span>
                                            <span className="ml-2 text-xs text-muted-foreground">
                                                <MoneyDisplay amount={d.remaining} /> left
                                            </span>
                                        </div>
                                        <Button size="sm" variant="ghost"
                                            onClick={() => setDepositForm({ ...d, amount: String(Math.min(d.remaining, invoice.due)) })}>
                                            <Wallet className="h-4 w-4" /> Apply
                                        </Button>
                                    </div>
                                ))}
                            </div>
                        </Section>
                    )}

                    {/* Cancel */}
                    {can('B9.1.void') && invoice.status !== 'cancelled' && invoice.paid <= 0.005 && (
                        <Section title="Danger" description="A bill with money on it can't die here — reverse receipts first (F-1).">
                            <Button size="sm" variant="destructive" className="w-full" onClick={() => setCancelOpen(true)}>
                                <Ban className="h-4 w-4" /> Cancel invoice
                            </Button>
                        </Section>
                    )}
                </div>
            </div>

            {/* Add line */}
            <Dialog open={addLineOpen} onOpenChange={setAddLineOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Add charge line</DialogTitle>
                        <DialogDescription>Catalogue pick (tariff-priced) or free text + price. The reason posts to the audit trail (F-4).</DialogDescription>
                    </DialogHeader>
                    {packageOptions.length > 0 && (
                        <FormField label="Package">
                            <SearchableSelect value={lineForm.package_id} placeholder="— bundle (expands into its services) —"
                                onChange={(v) => setLineForm((f) => ({ ...f, package_id: v, service_item_id: '', description: '', unit_price: '' }))}
                                options={packageOptions} />
                        </FormField>
                    )}
                    {!lineForm.package_id && (
                        <>
                            <FormField label="Service">
                                <SearchableSelect value={lineForm.service_item_id} placeholder="— service —"
                                    onChange={(v) => setLineForm((f) => ({ ...f, service_item_id: v, description: '', unit_price: '' }))}
                                    options={serviceOptions} />
                            </FormField>
                            <FormField label={lineForm.service_item_id ? 'Description override' : 'Free-text description'} required={!lineForm.service_item_id}>
                                <Input value={lineForm.description} maxLength={200}
                                    onChange={(e) => setLineForm((f) => ({ ...f, description: e.target.value }))} />
                            </FormField>
                        </>
                    )}
                    <div className="grid grid-cols-2 gap-3">
                        {!lineForm.package_id && (
                            <FormField label={lineForm.service_item_id ? 'Unit price (tariff)' : 'Unit price'} required={!lineForm.service_item_id}>
                                <Input type="number" step="any" min="0" value={lineForm.unit_price} disabled={!!lineForm.service_item_id}
                                    placeholder={lineForm.service_item_id ? 'Auto' : '0.00'}
                                    onChange={(e) => setLineForm((f) => ({ ...f, unit_price: e.target.value }))} />
                            </FormField>
                        )}
                        <FormField label="Quantity" required>
                            <Input type="number" step="any" min="0" value={lineForm.quantity}
                                onChange={(e) => setLineForm((f) => ({ ...f, quantity: e.target.value }))} />
                        </FormField>
                    </div>
                    <FormField label="Reason" required>
                        <Input value={lineForm.reason} maxLength={300}
                            placeholder="Why this charge?" onChange={(e) => setLineForm((f) => ({ ...f, reason: e.target.value }))} />
                    </FormField>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setAddLineOpen(false)}>Cancel</Button>
                        <Button onClick={submitLine}
                            disabled={!(lineForm.service_item_id || lineForm.package_id || lineForm.description.trim())
                                || !(parseFloat(lineForm.quantity) > 0)
                                || (!lineForm.service_item_id && !lineForm.package_id && !(parseFloat(lineForm.unit_price) >= 0))
                                || lineForm.reason.trim().length < 3}>
                            Post line
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Discount request */}
            <Dialog open={discountOpen} onOpenChange={setDiscountOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Request discount / waiver</DialogTitle>
                        <DialogDescription>F-4 reason mandatory; a different user approves it (Z-4) and the bill drops by a ledger line.</DialogDescription>
                    </DialogHeader>
                    <FormField label="Kind" required>
                        <SearchableSelect value={discountForm.kind}
                            onChange={(v) => setDiscountForm((f) => ({ ...f, kind: v, reason: '' }))}
                            options={[{ value: 'discount', label: 'Discount' }, { value: 'waiver', label: 'Waiver (charity)' }]} />
                    </FormField>
                    <div className="grid grid-cols-2 gap-3">
                        <FormField label="Mode" required>
                            <SearchableSelect value={discountForm.mode}
                                onChange={(v) => setDiscountForm((f) => ({ ...f, mode: v }))}
                                options={[{ value: 'percent', label: 'Percent of open total' }, { value: 'amount', label: 'Fixed amount' }]} />
                        </FormField>
                        <FormField label={discountForm.mode === 'percent' ? 'Percent (0–100)' : 'Amount'} required>
                            <Input type="number" step="any" min="0" value={discountForm.value}
                                onChange={(e) => setDiscountForm((f) => ({ ...f, value: e.target.value }))} />
                        </FormField>
                    </div>
                    <FormField label="Reason" required>
                        {/* A9.9/A9.10 — master list keyed by kind; free text when the list is empty. */}
                        {(discountForm.kind === 'waiver' ? waiverReasons : discountReasons).length > 0 ? (
                            <SearchableSelect value={discountForm.reason}
                                onChange={(v) => setDiscountForm((f) => ({ ...f, reason: v }))}
                                options={(discountForm.kind === 'waiver' ? waiverReasons : discountReasons)
                                    .map((r) => ({ value: r, label: r }))}
                                placeholder={discountForm.kind === 'waiver' ? '— waiver reason —' : '— discount type —'} />
                        ) : (
                            <Input value={discountForm.reason} maxLength={300}
                                placeholder="e.g. Staff dependant / social welfare"
                                onChange={(e) => setDiscountForm((f) => ({ ...f, reason: e.target.value }))} />
                        )}
                    </FormField>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setDiscountOpen(false)}>Cancel</Button>
                        <Button onClick={submitDiscount}
                            disabled={!(parseFloat(discountForm.value) > 0)
                                || (discountForm.mode === 'percent' && parseFloat(discountForm.value) > 100)
                                || discountForm.reason.trim().length < 3}>
                            Request
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Discount decision */}
            <Dialog open={!!decision} onOpenChange={() => setDecision(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{decision?.action === 'approve' ? 'Approve' : 'Reject'} {decision?.discount.kind}</DialogTitle>
                        <DialogDescription>
                            {decision?.action === 'approve'
                                ? `Posts a negative ledger line — ${decision?.discount.mode === 'percent' ? `${decision?.discount.value}% of the open total` : 'the fixed amount'}.`
                                : 'A note is mandatory for a rejection.'}
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label={decision?.action === 'approve' ? 'Note (optional)' : 'Rejection note'} required={decision?.action === 'reject'}>
                        <Input value={decisionNote} maxLength={300}
                            onChange={(e) => setDecisionNote(e.target.value)} />
                    </FormField>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setDecision(null)}>Cancel</Button>
                        <Button variant={decision?.action === 'approve' ? 'default' : 'destructive'}
                            onClick={submitDecision}
                            disabled={decision?.action === 'reject' && decisionNote.trim().length < 3}>
                            {decision?.action === 'approve' ? 'Approve' : 'Reject'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Payer assignment */}
            <Dialog open={payerOpen} onOpenChange={setPayerOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{payerPick === 'patient' ? 'Return bill to patient' : 'Bill a sponsor'}</DialogTitle>
                        <DialogDescription>
                            {payerPick === 'patient'
                                ? 'The patient owes the balance at the till — the bill is released for cashier collection.'
                                : 'Credit billing: the till refuses payments and the invoice claims through B9.4. Locked once money moves.'}
                        </DialogDescription>
                    </DialogHeader>
                    {payerPick !== 'patient' && (
                        <FormField label="Coverage" required>
                            <SearchableSelect value={payerPick}
                                onChange={setPayerPick}
                                options={coverages.map((c) => ({
                                    value: String(c.id),
                                    label: `${c.sponsor}${c.membership ? ` — ${c.membership}` : ''}${c.primary ? ' (primary)' : ''}`,
                                }))} />
                        </FormField>
                    )}
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setPayerOpen(false)}>Cancel</Button>
                        <Button onClick={submitPayer} disabled={!payerPick}>
                            {payerPick === 'patient' ? 'Return to patient' : 'Assign sponsor'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Claim prepare */}
            <Dialog open={claimOpen} onOpenChange={setClaimOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Prepare insurance claim</DialogTitle>
                        <DialogDescription>Creates a draft CLM- shell over this invoice — review and submit it to the sponsor.</DialogDescription>
                    </DialogHeader>
                    <FormField label="Notes (optional)">
                        <Textarea rows={3} value={claimNotes} maxLength={500}
                            onChange={(e) => setClaimNotes(e.target.value)} />
                    </FormField>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setClaimOpen(false)}>Cancel</Button>
                        <Button onClick={submitClaim}>Prepare claim</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Deposit apply */}
            <Dialog open={!!depositForm} onOpenChange={() => setDepositForm(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Apply {depositForm?.number}</DialogTitle>
                        <DialogDescription>
                            Posts a 'deposit'-method receipt on this invoice, bound to your open shift (F-6).
                            Deposit holds <MoneyDisplay amount={depositForm?.remaining} /> · bill owes <MoneyDisplay amount={invoice.due} />.
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Amount" required>
                        <Input type="number" step="any" min="0" value={depositForm?.amount ?? ''}
                            onChange={(e) => setDepositForm((f) => ({ ...f, amount: e.target.value }))} />
                    </FormField>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setDepositForm(null)}>Cancel</Button>
                        <Button onClick={submitDepositApply}
                            disabled={!(parseFloat(depositForm?.amount) > 0)
                                || parseFloat(depositForm?.amount) > Math.min(depositForm?.remaining ?? 0, invoice.due) + 0.005}>
                            Apply
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Cancel invoice */}
            <Dialog open={cancelOpen} onOpenChange={setCancelOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Cancel {invoice.number}</DialogTitle>
                        <DialogDescription>F-1: the invoice stays as cancelled history — never deleted.</DialogDescription>
                    </DialogHeader>
                    <FormField label="Reason" required>
                        <Input value={cancelReason} maxLength={300}
                            onChange={(e) => setCancelReason(e.target.value)} />
                    </FormField>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setCancelOpen(false)}>Keep invoice</Button>
                        <Button variant="destructive" onClick={submitCancel} disabled={cancelReason.trim().length < 3}>
                            Cancel invoice
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
