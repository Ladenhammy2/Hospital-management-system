<?php

namespace App\Http\Controllers;

use App\Models\PrintTemplate;
use App\Models\StockAdjustmentReason;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierReturn;
use App\Services\AuditLogger;
use App\Services\SupplierReturnService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** B10.11 — returns to supplier. Thin (K-4): rules live in
 *  SupplierReturnService; here we scope the worklist to the actor's
 *  assigned stores (I-9), validate shapes with company-scoped exists
 *  rules, re-verify document bindings under the tenant scope (S-7). */
class SupplierReturnController extends Controller
{
    /** Returns raised from any of the actor's assigned stores. */
    public function index(Request $request): Response
    {
        $storeIds = $request->user()->assignedStores()->pluck('stores.id');
        $from = $request->date('from')?->toDateString();
        $to = $request->date('to')?->toDateString();
        if ($from && $to && $to < $from) {
            [$from, $to] = [$to, $from];
        }

        $returns = SupplierReturn::with(['supplier:id,code,name', 'store:id,code,name',
            'items:id,supplier_return_id,drug_id,quantity,line_value',
            'createdBy:id,name', 'dispatchedBy:id,name'])
            ->whereIn('store_id', $storeIds)
            ->when($from, fn ($s) => $s->whereDate('created_at', '>=', $from))
            ->when($to, fn ($s) => $s->whereDate('created_at', '<=', $to))
            ->orderByDesc('id')->limit(200)->get()
            ->map(fn (SupplierReturn $r) => [
                'id' => $r->id,
                'number' => $r->rts_number,
                'supplier' => $r->supplier?->name,
                'store' => $r->store?->name,
                'status' => $r->status,
                'lines' => $r->items->count(),
                'credit_total' => (float) $r->credit_total,
                'credit_status' => $r->creditStatus(),
                'created_by' => $r->createdBy?->name,
                'dispatched_by' => $r->dispatchedBy?->name,
                'created_at' => $r->created_at?->toDateTimeString(),
            ]);

        return Inertia::render('SupplierReturns/Index', [
            'returns' => $returns,
            'filters' => ['from' => $from, 'to' => $to],
        ]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('SupplierReturns/Form', [
            'preset' => [
                'store_id' => (int) $request->query('store_id') ?: null,
                'supplier_id' => (int) $request->query('supplier_id') ?: null,
            ],
            'stores' => $this->assignedStores($request),
            'suppliers' => Supplier::forBranch($request->user()->branch_id)
                ->where('active', true)->orderBy('name')->get(['id', 'code', 'name']),
            'reasons' => $this->reasonOptions($request),
            'drugs' => \App\Models\Drug::forBranch($request->user()->branch_id)
                ->where('active', true)->orderBy('name')->limit(500)->get()
                ->map(fn ($d) => ['id' => $d->id, 'label' => $d->label()])->all(),
        ]);
    }

    /** Feed for the form: GRN lines still returnable to this supplier
     *  from this store (batch + remaining qty resolved server-side). */
    public function grnItems(Request $request, SupplierReturnService $svc): array
    {
        $data = $request->validate([
            'store_id' => ['required', Rule::exists('stores', 'id')
                ->where('company_id', $request->user()->company_id)],
            'supplier_id' => ['required', Rule::exists('suppliers', 'id')
                ->where('company_id', $request->user()->company_id)],
        ]);
        $store = $svc->storeFor($request->user(), (int) $data['store_id']);

        return $svc->returnableItems($store, Supplier::findOrFail($data['supplier_id']));
    }

    /** Feed for ad-hoc lines: batches of a drug held in the store —
     *  expired/quarantined included, they're the primary return
     *  reasons; the balance is ledger-derived (F-10). */
    public function batches(Request $request, SupplierReturnService $svc): array
    {
        $data = $request->validate([
            'store_id' => ['required', Rule::exists('stores', 'id')
                ->where('company_id', $request->user()->company_id)],
            'drug_id' => ['required', Rule::exists('drugs', 'id')
                ->where('company_id', $request->user()->company_id)],
        ]);
        $store = $svc->storeFor($request->user(), (int) $data['store_id']);

        return \App\Models\PharmacyBatch::where('store_id', $store->id)
            ->where('drug_id', $data['drug_id'])
            ->orderBy('expires_at')->get()
            ->map(fn ($b) => [
                'id' => $b->id,
                'batch_no' => $b->batch_no,
                'expires_at' => $b->expires_at?->toDateString(),
                'unit_cost' => $b->unit_cost !== null ? (float) $b->unit_cost : null,
                'quarantined' => (bool) $b->quarantined,
                'balance' => (float) \App\Models\PharmacyStockMovement::where('pharmacy_batch_id', $b->id)->sum('quantity'),
            ])
            ->filter(fn ($b) => $b['balance'] > 0.0005)->values()->all();
    }

    public function store(Request $request, SupplierReturnService $svc): RedirectResponse
    {
        $data = $request->validate([
            'store_id' => ['required', Rule::exists('stores', 'id')
                ->where('company_id', $request->user()->company_id)],
            'supplier_id' => ['required', Rule::exists('suppliers', 'id')
                ->where('company_id', $request->user()->company_id)],
            'note' => 'nullable|string|max:500',
            'items' => 'required|array|min:1',
            'items.*.grn_item_id' => ['nullable', Rule::exists('grn_items', 'id')
                ->where('company_id', $request->user()->company_id)],
            'items.*.drug_id' => ['nullable', Rule::exists('drugs', 'id')
                ->where('company_id', $request->user()->company_id)],
            'items.*.pharmacy_batch_id' => ['nullable', Rule::exists('pharmacy_batches', 'id')
                ->where('company_id', $request->user()->company_id)],
            'items.*.quantity' => 'required|numeric|gt:0',
            'items.*.adjustment_reason_id' => ['required', Rule::exists('stock_adjustment_reasons', 'id')
                ->where('company_id', $request->user()->company_id)],
            'items.*.note' => 'nullable|string|max:300',
        ]);

        $return = $svc->createReturn(
            $svc->storeFor($request->user(), (int) $data['store_id']),
            Supplier::findOrFail($data['supplier_id']),
            $data['items'], $data['note'] ?? null, $request->user());

        return to_route('supplier-returns.show', $return->id)
            ->with('success', "Return {$return->rts_number} drafted — a second user dispatches it (Z-4).");
    }

    public function show(Request $request, SupplierReturn $supplierReturn): Response
    {
        $user = $request->user();
        $supplierReturn->load(['supplier:id,code,name', 'store:id,code,name',
            'items.drug:id,name,strength,dosage_form_id', 'items.drug.dosageForm:id,name',
            'items.batch:id,batch_no,expires_at', 'items.reason:id,name', 'items.grnItem:id,goods_received_note_id',
            'items.grnItem.note:id,grn_number,purchase_order_id',
            'items.movement:id,type',
            'creditApplications.invoice:id,sinv_number,total,paid_total,status',
            'createdBy:id,name', 'dispatchedBy:id,name', 'refundedBy:id,name', 'writtenoffBy:id,name']);

        // Strict I-9 — a return is the business of its store; an
        // uninvolved user gets a 404, not a peek.
        $myStores = $user->assignedStores()->pluck('stores.id');
        abort_unless($myStores->contains($supplierReturn->store_id), 404);

        return Inertia::render('SupplierReturns/Show', [
            'ret' => [
                'id' => $supplierReturn->id,
                'number' => $supplierReturn->rts_number,
                'status' => $supplierReturn->status,
                'note' => $supplierReturn->note,
                'supplier' => $supplierReturn->supplier?->name,
                'store' => $supplierReturn->store?->name,
                'credit_total' => (float) $supplierReturn->credit_total,
                'credit_open' => $supplierReturn->creditOpen(),
                'credit_status' => $supplierReturn->creditStatus(),
                'refund_amount' => $supplierReturn->refund_amount !== null ? (float) $supplierReturn->refund_amount : null,
                'refund_note' => $supplierReturn->refund_note,
                'writeoff_amount' => $supplierReturn->writeoff_amount !== null ? (float) $supplierReturn->writeoff_amount : null,
                'writeoff_reason' => $supplierReturn->writeoff_reason,
                'created_by' => $supplierReturn->createdBy?->name,
                'dispatched_by' => $supplierReturn->dispatchedBy?->name,
                'dispatched_at' => $supplierReturn->dispatched_at?->toDateTimeString(),
                'cancel_reason' => $supplierReturn->cancel_reason,
                'refunded_by' => $supplierReturn->refundedBy?->name,
                'writtenoff_by' => $supplierReturn->writtenoffBy?->name,
                'own_return' => (int) $supplierReturn->created_by === (int) $user->id,
                'own_dispatch' => (int) $supplierReturn->dispatched_by === (int) $user->id,
                'can_dispatch' => $myStores->contains($supplierReturn->store_id),
                'created_at' => $supplierReturn->created_at?->toDateTimeString(),
            ],
            'items' => $supplierReturn->items->map(fn ($i) => [
                'id' => $i->id,
                'drug' => $i->drug?->label(),
                'controlled' => (bool) $i->drug?->controlled,
                'grn' => $i->grnItem?->note?->grn_number,
                'batch_no' => $i->batch?->batch_no,
                'expires_at' => $i->batch?->expires_at?->toDateString(),
                'quantity' => (float) $i->quantity,
                'unit_cost' => (float) $i->unit_cost,
                'line_value' => (float) $i->line_value,
                'reason' => $i->reason?->name,
                'leg_posted' => (bool) $i->pharmacy_stock_movement_id,
                'note' => $i->note,
            ])->all(),
            'applications' => $supplierReturn->creditApplications->map(fn ($a) => [
                'id' => $a->id,
                'invoice' => $a->invoice?->sinv_number,
                'invoice_id' => $a->supplier_invoice_id,
                'amount' => (float) $a->amount,
            ])->all(),
            'creditInvoices' => $supplierReturn->status === 'dispatched' && $supplierReturn->creditOpen() > 0.004
                ? SupplierInvoice::where('supplier_id', $supplierReturn->supplier_id)
                    ->where('status', 'matched')
                    ->orderByDesc('id')->limit(20)->get()
                    ->map(fn ($i) => [
                        'id' => $i->id,
                        'sinv_number' => $i->sinv_number,
                        'balance' => $i->balanceDue(),
                    ])
                    ->filter(fn ($i) => $i['balance'] > 0.004)->values()->all()
                : [],
        ]);
    }

    public function dispatch(SupplierReturn $supplierReturn, SupplierReturnService $svc): RedirectResponse
    {
        $r = $svc->dispatchReturn($supplierReturn, request()->user());

        return back()->with('success', "{$r->rts_number} dispatched — stock left the store, credit "
            . number_format((float) $r->credit_total, 2) . ' open.');
    }

    public function cancel(Request $request, SupplierReturn $supplierReturn, SupplierReturnService $svc): RedirectResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:300']);
        $r = $svc->cancelReturn($supplierReturn, $data['reason'], $request->user());

        return back()->with('success', "{$r->rts_number} cancelled.");
    }

    public function credit(Request $request, SupplierReturn $supplierReturn, SupplierReturnService $svc): RedirectResponse
    {
        $data = $request->validate([
            'supplier_invoice_id' => ['required', Rule::exists('supplier_invoices', 'id')
                ->where('company_id', $request->user()->company_id)],
            'amount' => 'required|numeric|gt:0',
        ]);

        $svc->applyCredit($supplierReturn, SupplierInvoice::findOrFail($data['supplier_invoice_id']),
            (float) $data['amount'], $request->user());

        return back()->with('success', "Credit applied to {$supplierReturn->rts_number}.");
    }

    public function writeoff(Request $request, SupplierReturn $supplierReturn, SupplierReturnService $svc): RedirectResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:300']);
        $r = $svc->writeOffCredit($supplierReturn, $data['reason'], $request->user());

        return back()->with('success', "{$r->rts_number} credit written off.");
    }

    public function refund(Request $request, SupplierReturn $supplierReturn, SupplierReturnService $svc): RedirectResponse
    {
        $data = $request->validate(['note' => 'required|string|max:300']);
        $r = $svc->recordRefund($supplierReturn, $data['note'], $request->user());

        return back()->with('success', "{$r->rts_number} credit refunded.");
    }

    /** Dispatch note — the paper the supplier signs when taking goods
     *  back. Dispatched documents only (a draft isn't an official
     *  note); every render counts, reprints are COPY (F-9). */
    public function print(Request $request, SupplierReturn $supplierReturn): Response
    {
        abort_unless($supplierReturn->status === 'dispatched', 404);

        $supplierReturn->load(['supplier:id,code,name,contact_person,phone,email,address',
            'store:id,code,name',
            'items.drug:id,name,strength,dosage_form_id', 'items.drug.dosageForm:id,name',
            'items.batch:id,batch_no,expires_at', 'items.reason:id,name',
            'items.grnItem:id,goods_received_note_id', 'items.grnItem.note:id,grn_number',
            'createdBy:id,name', 'dispatchedBy:id,name']);

        $supplierReturn->increment('printed_count');

        AuditLogger::record('print', $supplierReturn, new: [
            'rts' => $supplierReturn->rts_number,
            'copy' => $supplierReturn->printed_count > 1,
        ], module: 'procurement', pageKey: 'B10.11', user: $request->user(),
            reason: "Return {$supplierReturn->rts_number} printed");

        return Inertia::render('SupplierReturns/Print', [
            'copy' => $supplierReturn->printed_count > 1,
            'template' => PrintTemplate::forDoc('supplier_return')?->toDoc(),
            'ret' => [
                'id' => $supplierReturn->id,
                'number' => $supplierReturn->rts_number,
                'supplier' => $supplierReturn->supplier?->name,
                'supplier_detail' => $supplierReturn->supplier ? [
                    'contact' => $supplierReturn->supplier->contact_person,
                    'phone' => $supplierReturn->supplier->phone,
                    'email' => $supplierReturn->supplier->email,
                    'address' => $supplierReturn->supplier->address,
                ] : null,
                'store' => $supplierReturn->store?->name,
                'note' => $supplierReturn->note,
                'credit_total' => (float) $supplierReturn->credit_total,
                'created_by' => $supplierReturn->createdBy?->name,
                'dispatched_by' => $supplierReturn->dispatchedBy?->name,
                'dispatched_at' => $supplierReturn->dispatched_at?->toDateTimeString(),
                'created_at' => $supplierReturn->created_at?->toDateTimeString(),
            ],
            'items' => $supplierReturn->items->map(fn ($i) => [
                'drug' => $i->drug?->label(),
                'grn' => $i->grnItem?->note?->grn_number,
                'batch_no' => $i->batch?->batch_no,
                'expires_at' => $i->batch?->expires_at?->toDateString(),
                'quantity' => (float) $i->quantity,
                'unit_cost' => (float) $i->unit_cost,
                'line_value' => (float) $i->line_value,
                'reason' => $i->reason?->name,
            ])->all(),
        ]);
    }

    // --------------------------------------------------------------
    // helpers

    protected function assignedStores(Request $request): array
    {
        return Store::forBranch($request->user()->branch_id)
            ->where('active', true)
            ->whereHas('assignedUsers', fn ($s) => $s->where('users.id', $request->user()->id))
            ->orderBy('display_order')->orderBy('id')
            ->get(['id', 'code', 'name', 'store_type'])->all();
    }

    protected function reasonOptions(Request $request): array
    {
        return StockAdjustmentReason::forBranch($request->user()->branch_id)
            ->where('active', true)->orderBy('name')
            ->get(['id', 'name', 'requires_approval'])->all();
    }
}
