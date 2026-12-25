<?php

namespace App\Http\Controllers;

use App\Models\Drug;
use App\Models\PrintTemplate;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Services\AuditLogger;
use App\Services\ProcurementService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** B10.1–B10.4 — the procurement HTTP surface. Every rule lives in
 *  ProcurementService (K-4): this controller validates shapes (V-1),
 *  resolves the actor's assigned store (I-9) and routes work. Route
 *  binding + tenant scopes make foreign documents 404 (S-19); the
 *  permission middleware logs its own denials (U-2). */
class ProcurementController extends Controller
{
    // ==================== B10.1 — requisitions ====================

    public function requisitions(Request $request): Response
    {
        $status = $request->string('status')->toString();
        $q = trim($request->string('q')->toString());
        $from = $request->date('from')?->toDateString();
        $to = $request->date('to')?->toDateString();
        if ($from && $to && $to < $from) {
            [$from, $to] = [$to, $from];
        }

        $rows = PurchaseRequisition::with(['store:id,code,name', 'requestedBy:id,name', 'supplier:id,name'])
            ->withCount('items')
            ->when($status && in_array($status, PurchaseRequisition::STATUSES, true),
                fn ($s) => $s->where('status', $status))
            ->when($q !== '', fn ($s) => $s->where('requisition_number', 'like', "%{$q}%"))
            ->when($from, fn ($s) => $s->whereDate('created_at', '>=', $from))
            ->when($to, fn ($s) => $s->whereDate('created_at', '<=', $to))
            ->orderByDesc('id')->limit(200)->get()
            ->map(fn (PurchaseRequisition $r) => [
                'id' => $r->id,
                'number' => $r->requisition_number,
                'store' => $r->store?->code,
                'supplier' => $r->supplier?->name,
                'requested_by' => $r->requestedBy?->name,
                'requested_by_id' => $r->requested_by,
                'items' => $r->items_count,
                'needed_by' => $r->needed_by?->toDateString(),
                'status' => $r->status,
                'created_at' => $r->created_at?->toDateTimeString(),
            ]);

        return Inertia::render('Procurement/Requisitions', [
            'rows' => $rows,
            'filters' => ['status' => $status, 'q' => $q, 'from' => $from, 'to' => $to],
            'stats' => [
                'submitted' => PurchaseRequisition::where('status', 'submitted')->count(),
                'draft' => PurchaseRequisition::where('status', 'draft')->count(),
                'approved' => PurchaseRequisition::where('status', 'approved')->count(),
            ],
        ]);
    }

    /** B10.1 — requisition detail: the ask's lines, its approver/
     *  cancellation trail, and any POs converted off it. */
    public function requisitionShow(Request $request, PurchaseRequisition $requisition): Response
    {
        $user = $request->user();
        $requisition->load([
            'store:id,code,name',
            'supplier:id,code,name,contact_person,phone,email',
            'requestedBy:id,name', 'approvedBy:id,name', 'cancelledBy:id,name',
            'items.drug:id,name,strength,dosage_form_id', 'items.drug.dosageForm:id,name',
            'orders:id,purchase_requisition_id,po_number,status,total,created_at',
        ]);

        return Inertia::render('Procurement/RequisitionShow', [
            'requisition' => [
                'id' => $requisition->id,
                'number' => $requisition->requisition_number,
                'status' => $requisition->status,
                'store' => $requisition->store?->code,
                'supplier' => $requisition->supplier?->name,
                'supplier_detail' => $requisition->supplier ? [
                    'contact' => $requisition->supplier->contact_person,
                    'phone' => $requisition->supplier->phone,
                    'email' => $requisition->supplier->email,
                ] : null,
                'requested_by' => $requisition->requestedBy?->name,
                'approved_by' => $requisition->approvedBy?->name,
                'approved_at' => $requisition->approved_at?->toDateTimeString(),
                'needed_by' => $requisition->needed_by?->toDateString(),
                'note' => $requisition->note,
                'reject_reason' => $requisition->reject_reason,
                'cancelled_by' => $requisition->cancelledBy?->name,
                'cancelled_at' => $requisition->cancelled_at?->toDateTimeString(),
                'cancel_reason' => $requisition->cancel_reason,
                'created_at' => $requisition->created_at?->toDateTimeString(),
                // Z-4 convenience flag — the service enforces too.
                'own_doc' => (int) $requisition->requested_by === (int) $user->id,
            ],
            'items' => $requisition->items->map(fn ($i) => [
                'id' => $i->id,
                'drug' => $i->drug?->label(),
                'quantity' => (float) $i->quantity,
                'note' => $i->note,
            ])->all(),
            'orders' => $requisition->orders->map(fn ($o) => [
                'id' => $o->id,
                'number' => $o->po_number,
                'status' => $o->status,
                'total' => (float) $o->total,
                'created_at' => $o->created_at?->toDateTimeString(),
            ])->all(),
        ]);
    }

    public function requisitionForm(Request $request, ProcurementService $proc): Response
    {
        return Inertia::render('Procurement/RequisitionForm', [
            'stores' => $this->assignedStores($request),
            'drugs' => $this->drugOptions($request),
            'suppliers' => Supplier::forBranch($request->user()->branch_id)->where('active', true)
                ->orderBy('name')->get(['id', 'name', 'code']),
        ]);
    }

    public function storeRequisition(Request $request, ProcurementService $proc): RedirectResponse
    {
        $data = $request->validate([
            'store_id' => ['nullable', 'integer'],
            'supplier_id' => ['required', 'integer',
                Rule::exists('suppliers', 'id')->where('company_id', $request->user()->company_id)],
            'needed_by' => ['nullable', 'date', 'after_or_equal:today'],
            'note' => ['nullable', 'string', 'max:500'],
            'submit' => ['boolean'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.drug_id' => ['required', 'integer',
                Rule::exists('drugs', 'id')->where('company_id', $request->user()->company_id)],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999'],
            'lines.*.note' => ['nullable', 'string', 'max:300'],
        ]);

        $store = $proc->storeFor($request->user(), $data['store_id'] ?? null);
        $req = $proc->createRequisition($store, Supplier::findOrFail($data['supplier_id']), $data['lines'],
            $data['needed_by'] ?? null, $data['note'] ?? null, $request->user());

        if ($data['submit'] ?? false) {
            $req = $proc->submitRequisition($req, $request->user());
        }

        return to_route('procurement.requisitions')
            ->with('success', "Requisition {$req->requisition_number} ".(($data['submit'] ?? false) ? 'submitted for approval.' : 'saved as draft.'));
    }

    /** The edit form for a DRAFT requisition — same picker feeds as
     *  create, plus the document's current values. */
    public function editRequisition(Request $request, PurchaseRequisition $requisition): Response
    {
        if (! in_array($requisition->status, ['draft', 'submitted'], true)) {
            return to_route('procurement.requisitions')
                ->with('error', "Requisition {$requisition->requisition_number} is {$requisition->status} — only unapproved requisitions can be edited.");
        }

        $requisition->load('items:id,purchase_requisition_id,drug_id,quantity,note');

        return Inertia::render('Procurement/RequisitionForm', [
            'stores' => $this->assignedStores($request),
            'drugs' => $this->drugOptions($request),
            'suppliers' => Supplier::forBranch($request->user()->branch_id)->where('active', true)
                ->orderBy('name')->get(['id', 'name', 'code']),
            'requisition' => [
                'id' => $requisition->id,
                'number' => $requisition->requisition_number,
                'status' => $requisition->status,
                'store_id' => $requisition->store_id,
                'supplier_id' => $requisition->supplier_id,
                'needed_by' => $requisition->needed_by?->toDateString(),
                'note' => $requisition->note,
                'items' => $requisition->items->map(fn ($i) => [
                    'drug_id' => $i->drug_id, 'quantity' => (float) $i->quantity, 'note' => $i->note,
                ])->all(),
            ],
        ]);
    }

    public function updateRequisition(Request $request, PurchaseRequisition $requisition, ProcurementService $proc): RedirectResponse
    {
        $data = $request->validate([
            'supplier_id' => ['required', 'integer',
                Rule::exists('suppliers', 'id')->where('company_id', $request->user()->company_id)],
            'needed_by' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:500'],
            'submit' => ['boolean'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.drug_id' => ['required', 'integer',
                Rule::exists('drugs', 'id')->where('company_id', $request->user()->company_id)],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999'],
            'lines.*.note' => ['nullable', 'string', 'max:300'],
        ]);

        $req = $proc->updateRequisition($requisition, Supplier::findOrFail($data['supplier_id']),
            $data['lines'], $data['needed_by'] ?? null, $data['note'] ?? null, $request->user());

        if ($data['submit'] ?? false) {
            $req = $proc->submitRequisition($req, $request->user());
        }

        return to_route('procurement.requisitions')
            ->with('success', "Requisition {$req->requisition_number} ".(($data['submit'] ?? false) ? 'saved and submitted for approval.' : 'updated.'));
    }

    public function cancelRequisition(Request $request, PurchaseRequisition $requisition, ProcurementService $proc): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300']]);
        $proc->cancelRequisition($requisition, $data['reason'], $request->user());

        return back()->with('success', "Requisition {$requisition->requisition_number} cancelled.");
    }

    public function submitRequisition(Request $request, PurchaseRequisition $requisition, ProcurementService $proc): RedirectResponse
    {
        $proc->submitRequisition($requisition, $request->user());

        return back()->with('success', "Requisition {$requisition->requisition_number} submitted.");
    }

    public function approveRequisition(Request $request, PurchaseRequisition $requisition, ProcurementService $proc): RedirectResponse
    {
        $proc->approveRequisition($requisition, $request->user());

        return back()->with('success', "Requisition {$requisition->requisition_number} approved.");
    }

    public function rejectRequisition(Request $request, PurchaseRequisition $requisition, ProcurementService $proc): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300']]);
        $proc->rejectRequisition($requisition, $data['reason'], $request->user());

        return back()->with('success', "Requisition {$requisition->requisition_number} rejected.");
    }

    // ==================== B10.2 — purchase orders ====================

    public function orders(Request $request): Response
    {
        $status = $request->string('status')->toString();
        $q = trim($request->string('q')->toString());

        $from = $request->date('from')?->toDateString();
        $to = $request->date('to')?->toDateString();
        if ($from && $to && $to < $from) {
            [$from, $to] = [$to, $from];
        }

        $rows = PurchaseOrder::with(['supplier:id,name', 'store:id,code', 'approvedBy:id,name'])
            ->withCount('items')
            ->when($status && in_array($status, PurchaseOrder::STATUSES, true),
                fn ($s) => $s->where('status', $status))
            ->when($q !== '', fn ($s) => $s->where(fn ($w) => $w
                ->where('po_number', 'like', "%{$q}%")
                ->orWhereHas('supplier', fn ($p) => $p->where('name', 'like', "%{$q}%"))))
            ->when($from, fn ($s) => $s->whereDate('created_at', '>=', $from))
            ->when($to, fn ($s) => $s->whereDate('created_at', '<=', $to))
            ->orderByDesc('id')->limit(200)->get()
            ->map(fn (PurchaseOrder $po) => [
                'id' => $po->id,
                'number' => $po->po_number,
                'supplier' => $po->supplier?->name,
                'store' => $po->store?->code,
                'items' => $po->items_count,
                'total' => (float) $po->total,
                'expected_on' => $po->expected_on?->toDateString(),
                'status' => $po->status,
                'created_at' => $po->created_at?->toDateTimeString(),
            ]);

        return Inertia::render('Procurement/Orders', [
            'rows' => $rows,
            'filters' => ['status' => $status, 'q' => $q, 'from' => $from, 'to' => $to],
            'stats' => [
                'awaiting_approval' => PurchaseOrder::where('status', 'pending_approval')->count(),
                'receivable' => PurchaseOrder::whereIn('status', PurchaseOrder::RECEIVABLE)->count(),
                'open_value' => (float) PurchaseOrder::whereIn('status', PurchaseOrder::RECEIVABLE)->sum('total'),
            ],
        ]);
    }

    public function orderForm(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('Procurement/OrderForm', [
            'stores' => $this->assignedStores($request),
            'suppliers' => Supplier::forBranch($user->branch_id)->where('active', true)
                ->orderBy('name')->get(['id', 'name', 'code']),
            'drugs' => $this->drugOptions($request),
            'requisitions' => PurchaseRequisition::with('items:id,purchase_requisition_id,drug_id,quantity')
                ->where('status', 'approved')->orderByDesc('id')->limit(50)->get()
                ->map(fn (PurchaseRequisition $r) => [
                    'id' => $r->id,
                    'number' => $r->requisition_number,
                    'supplier_id' => $r->supplier_id,
                    'items' => $r->items->map(fn ($i) => [
                        'drug_id' => $i->drug_id, 'quantity' => (float) $i->quantity,
                    ])->all(),
                ]),
        ]);
    }

    public function storeOrder(Request $request, ProcurementService $proc): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'store_id' => ['nullable', 'integer'],
            'supplier_id' => ['required', 'integer',
                Rule::exists('suppliers', 'id')->where('company_id', $user->company_id)],
            'purchase_requisition_id' => ['nullable', 'integer',
                Rule::exists('purchase_requisitions', 'id')->where('branch_id', $user->branch_id)],
            'expected_on' => ['nullable', 'date', 'after_or_equal:today'],
            'note' => ['nullable', 'string', 'max:500'],
            'submit' => ['boolean'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.drug_id' => ['required', 'integer',
                Rule::exists('drugs', 'id')->where('company_id', $user->company_id)],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999'],
            'lines.*.unit_price' => ['required', 'numeric', 'gte:0', 'max:99999999'],
        ]);

        $store = $proc->storeFor($user, $data['store_id'] ?? null);
        $supplier = Supplier::findOrFail($data['supplier_id']);
        $req = ! empty($data['purchase_requisition_id'])
            ? PurchaseRequisition::findOrFail($data['purchase_requisition_id'])
            : null;

        $po = $proc->createOrder($store, $supplier, $data['lines'], $req,
            $data['expected_on'] ?? null, $data['note'] ?? null, $user);

        if ($data['submit'] ?? false) {
            $proc->submitOrder($po, $user);
        }

        return to_route('procurement.orders')
            ->with('success', "Purchase order {$po->po_number} created.");
    }

    public function order(Request $request, PurchaseOrder $purchaseOrder): Response
    {
        $user = $request->user();
        $purchaseOrder->load([
            'supplier:id,code,name,contact_person,phone,email',
            'store:id,code,name',
            'createdBy:id,name', 'approvedBy:id,name', 'requisition:id,requisition_number',
            'items.drug:id,name,strength,dosage_form_id', 'items.drug.dosageForm:id,name',
            'grns.items:id,goods_received_note_id,purchase_order_item_id,drug_id,qty_received,qty_rejected',
            'grns.receivedBy:id,name',
        ]);

        $items = $purchaseOrder->items->map(fn ($i) => [
            'id' => $i->id,
            'drug' => $i->drug?->label(),
            'quantity' => (float) $i->quantity,
            'unit_price' => (float) $i->unit_price,
            'line_total' => (float) $i->line_total,
            'received' => (float) $i->received_qty,
            'open' => $i->openQty(),
        ])->all();

        return Inertia::render('Procurement/OrderShow', [
            'order' => [
                'id' => $purchaseOrder->id,
                'number' => $purchaseOrder->po_number,
                'status' => $purchaseOrder->status,
                'supplier_id' => $purchaseOrder->supplier_id,
                'store_id' => $purchaseOrder->store_id,
                'supplier' => $purchaseOrder->supplier?->name,
                'supplier_detail' => $purchaseOrder->supplier ? [
                    'contact' => $purchaseOrder->supplier->contact_person,
                    'phone' => $purchaseOrder->supplier->phone,
                    'email' => $purchaseOrder->supplier->email,
                ] : null,
                'store' => $purchaseOrder->store?->code,
                'requisition' => $purchaseOrder->requisition?->requisition_number,
                'created_by' => $purchaseOrder->createdBy?->name,
                'approved_by' => $purchaseOrder->approvedBy?->name,
                'approved_at' => $purchaseOrder->approved_at?->toDateTimeString(),
                'expected_on' => $purchaseOrder->expected_on?->toDateString(),
                'total' => (float) $purchaseOrder->total,
                'note' => $purchaseOrder->note,
                'cancel_reason' => $purchaseOrder->cancel_reason,
                'created_at' => $purchaseOrder->created_at?->toDateTimeString(),
                'emailed_to' => $purchaseOrder->emailed_to,
                'emailed_at' => $purchaseOrder->emailed_at?->toDateTimeString(),
                'emailable' => in_array($purchaseOrder->status, PurchaseOrder::EMAILABLE, true),
                // Z-4 convenience flags — the service enforces too.
                'own_doc' => (int) $purchaseOrder->created_by === (int) $user->id,
                'receivable' => $purchaseOrder->isReceivable(),
                'approval_limit' => $user->permissionLimit('B10.2'),
            ],
            'items' => $items,
            'grns' => $purchaseOrder->grns->map(fn ($g) => [
                'id' => $g->id,
                'number' => $g->grn_number,
                'received_by' => $g->receivedBy?->name,
                'received_at' => $g->received_at?->toDateTimeString(),
                'lines' => $g->items->count(),
                'received_qty' => (float) $g->items->sum('qty_received'),
                'rejected_qty' => (float) $g->items->sum('qty_rejected'),
            ])->all(),
        ]);
    }

    /** The edit form for a DRAFT PO — reuses the create pickers; the
     *  requisition link itself is immutable (the conversion already
     *  happened). */
    public function editOrder(Request $request, PurchaseOrder $purchaseOrder): Response
    {
        if (! in_array($purchaseOrder->status, ['draft', 'pending_approval'], true)) {
            return to_route('procurement.orders.show', $purchaseOrder)
                ->with('error', "Order {$purchaseOrder->po_number} is {$purchaseOrder->status} — only unapproved orders can be edited.");
        }

        $purchaseOrder->load('items:id,purchase_order_id,drug_id,quantity,unit_price', 'requisition:id,requisition_number,supplier_id');
        $user = $request->user();

        return Inertia::render('Procurement/OrderForm', [
            'stores' => $this->assignedStores($request),
            'suppliers' => Supplier::forBranch($user->branch_id)->where('active', true)
                ->orderBy('name')->get(['id', 'name', 'code']),
            'drugs' => $this->drugOptions($request),
            'requisitions' => [],
            'order' => [
                'id' => $purchaseOrder->id,
                'number' => $purchaseOrder->po_number,
                'status' => $purchaseOrder->status,
                'store_id' => $purchaseOrder->store_id,
                'supplier_id' => $purchaseOrder->supplier_id,
                'requisition_number' => $purchaseOrder->requisition?->requisition_number,
                // When the requisition named a vendor, the supplier stays locked.
                'locked_supplier_id' => $purchaseOrder->requisition?->supplier_id,
                'expected_on' => $purchaseOrder->expected_on?->toDateString(),
                'note' => $purchaseOrder->note,
                'items' => $purchaseOrder->items->map(fn ($i) => [
                    'drug_id' => $i->drug_id, 'quantity' => (float) $i->quantity,
                    'unit_price' => (float) $i->unit_price,
                ])->all(),
            ],
        ]);
    }

    public function updateOrder(Request $request, PurchaseOrder $purchaseOrder, ProcurementService $proc): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'supplier_id' => ['required', 'integer',
                Rule::exists('suppliers', 'id')->where('company_id', $user->company_id)],
            'expected_on' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:500'],
            'submit' => ['boolean'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.drug_id' => ['required', 'integer',
                Rule::exists('drugs', 'id')->where('company_id', $user->company_id)],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999'],
            'lines.*.unit_price' => ['required', 'numeric', 'gte:0', 'max:99999999'],
        ]);

        $po = $proc->updateOrder($purchaseOrder, Supplier::findOrFail($data['supplier_id']),
            $data['lines'], $data['expected_on'] ?? null, $data['note'] ?? null, $user);

        if ($data['submit'] ?? false) {
            $proc->submitOrder($po, $user);
        }

        return to_route('procurement.orders.show', $po)
            ->with('success', "Order {$po->po_number} ".(($data['submit'] ?? false) ? 'saved and submitted for approval.' : 'updated.'));
    }

    public function submitOrder(Request $request, PurchaseOrder $purchaseOrder, ProcurementService $proc): RedirectResponse
    {
        $proc->submitOrder($purchaseOrder, $request->user());

        return back()->with('success', "Order {$purchaseOrder->po_number} submitted for approval.");
    }

    public function approveOrder(Request $request, PurchaseOrder $purchaseOrder, ProcurementService $proc): RedirectResponse
    {
        $proc->approveOrder($purchaseOrder, $request->user());

        return back()->with('success', "Order {$purchaseOrder->po_number} approved.");
    }

    public function sendOrder(Request $request, PurchaseOrder $purchaseOrder, ProcurementService $proc): RedirectResponse
    {
        $proc->markSent($purchaseOrder, $request->user());

        return back()->with('success', "Order {$purchaseOrder->po_number} marked sent to supplier.");
    }

    public function cancelOrder(Request $request, PurchaseOrder $purchaseOrder, ProcurementService $proc): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300']]);
        $proc->cancelOrder($purchaseOrder, $data['reason'], $request->user());

        return back()->with('success', "Order {$purchaseOrder->po_number} cancelled.");
    }

    public function closeOrder(Request $request, PurchaseOrder $purchaseOrder, ProcurementService $proc): RedirectResponse
    {
        $proc->closeOrder($purchaseOrder, $request->user());

        return back()->with('success', "Order {$purchaseOrder->po_number} closed.");
    }

    /** The printable PO document. F-9 — every render counts; reprints
     *  carry a COPY watermark. S-7 — re-verify under tenant scope
     *  (route binding resolves before ResolveTenantContext). */
    public function printOrder(Request $request, PurchaseOrder $purchaseOrder): Response
    {
        abort_unless(PurchaseOrder::whereKey($purchaseOrder->id)->exists(), 404);

        $purchaseOrder->load([
            'supplier:id,code,name,contact_person,phone,email,address',
            'store:id,code,name',
            'createdBy:id,name', 'approvedBy:id,name',
            'requisition:id,requisition_number',
            'items.drug:id,name,strength,dosage_form_id', 'items.drug.dosageForm:id,name',
        ]);

        $purchaseOrder->increment('printed_count');

        AuditLogger::record('print', $purchaseOrder, new: [
            'po' => $purchaseOrder->po_number,
            'copy' => $purchaseOrder->printed_count > 1,
        ], module: 'procurement', pageKey: 'B10.2', user: $request->user(),
            reason: "PO {$purchaseOrder->po_number} printed");

        return Inertia::render('Procurement/OrderPrint', [
            'copy' => $purchaseOrder->printed_count > 1,
            'template' => PrintTemplate::forDoc('purchase_order')?->toDoc(),
            'order' => [
                'id' => $purchaseOrder->id,
                'number' => $purchaseOrder->po_number,
                'status' => $purchaseOrder->status,
                'supplier' => $purchaseOrder->supplier?->name,
                'supplier_detail' => $purchaseOrder->supplier ? [
                    'contact' => $purchaseOrder->supplier->contact_person,
                    'phone' => $purchaseOrder->supplier->phone,
                    'email' => $purchaseOrder->supplier->email,
                    'address' => $purchaseOrder->supplier->address,
                ] : null,
                'store' => $purchaseOrder->store?->name,
                'requisition' => $purchaseOrder->requisition?->requisition_number,
                'created_by' => $purchaseOrder->createdBy?->name,
                'approved_by' => $purchaseOrder->approvedBy?->name,
                'approved_at' => $purchaseOrder->approved_at?->toDateTimeString(),
                'expected_on' => $purchaseOrder->expected_on?->toDateString(),
                'created_at' => $purchaseOrder->created_at?->toDateTimeString(),
                'total' => (float) $purchaseOrder->total,
                'note' => $purchaseOrder->note,
            ],
            'items' => $purchaseOrder->items->map(fn ($i) => [
                'drug' => $i->drug?->label(),
                'quantity' => (float) $i->quantity,
                'unit_price' => (float) $i->unit_price,
                'line_total' => (float) $i->line_total,
            ])->all(),
        ]);
    }

    public function emailOrder(Request $request, PurchaseOrder $purchaseOrder, ProcurementService $proc): RedirectResponse
    {
        abort_unless(PurchaseOrder::whereKey($purchaseOrder->id)->exists(), 404); // S-7

        $data = $request->validate([
            'to' => ['nullable', 'email', 'max:190'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $proc->emailOrder($purchaseOrder, $data['to'] ?? null, $data['note'] ?? null, $request->user());

        return back()->with('success', "Order {$purchaseOrder->po_number} emailed to {$purchaseOrder->fresh()->emailed_to}.");
    }

    // ==================== B10.3 — goods received note ====================

    public function grnForm(Request $request, PurchaseOrder $purchaseOrder, ProcurementService $proc): Response
    {
        // I-9 check happens in postGrn too; resolve here so the page
        // can render a clear error state instead of a dead form.
        $purchaseOrder->load([
            'items.drug:id,name,strength,dosage_form_id', 'items.drug.dosageForm:id,name',
            'supplier:id,name',
        ]);

        return Inertia::render('Procurement/GrnForm', [
            'order' => [
                'id' => $purchaseOrder->id,
                'number' => $purchaseOrder->po_number,
                'status' => $purchaseOrder->status,
                'supplier' => $purchaseOrder->supplier?->name,
                'receivable' => $purchaseOrder->isReceivable(),
                'assigned' => $purchaseOrder->store->hasAssignedUser($request->user()),
            ],
            'items' => $purchaseOrder->items->map(fn ($i) => [
                'id' => $i->id,
                'drug' => $i->drug?->label(),
                'ordered' => (float) $i->quantity,
                'received' => (float) $i->received_qty,
                'open' => $i->openQty(),
                'unit_price' => (float) $i->unit_price,
            ])->all(),
        ]);
    }

    public function postGrn(Request $request, PurchaseOrder $purchaseOrder, ProcurementService $proc): RedirectResponse
    {
        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.po_item_id' => ['required', 'integer'],
            'lines.*.qty_received' => ['nullable', 'numeric', 'gte:0', 'max:999999'],
            'lines.*.qty_rejected' => ['nullable', 'numeric', 'gte:0', 'max:999999'],
            'lines.*.reject_reason' => ['nullable', 'string', 'max:300'],
            'lines.*.batch_no' => ['nullable', 'string', 'max:60'],
            'lines.*.expires_at' => ['nullable', 'date'],
            'lines.*.unit_cost' => ['nullable', 'numeric', 'gte:0'],
        ]);

        $grn = $proc->postGrn($purchaseOrder, $data['lines'], $data['note'] ?? null, $request->user());

        return to_route('procurement.orders.show', $purchaseOrder)
            ->with('success', "GRN {$grn->grn_number} posted — stock received.");
    }

    // ==================== B10.4 — supplier invoices ====================

    public function invoices(Request $request): Response
    {
        $status = $request->string('status')->toString();
        $q = trim($request->string('q')->toString());
        $from = $request->date('from')?->toDateString();
        $to = $request->date('to')?->toDateString();
        if ($from && $to && $to < $from) {
            [$from, $to] = [$to, $from];
        }

        $rows = SupplierInvoice::with(['supplier:id,name', 'order:id,po_number', 'confirmedBy:id,name'])
            ->withCount('items')
            ->when($status && in_array($status, SupplierInvoice::STATUSES, true),
                fn ($s) => $s->where('status', $status))
            ->when($q !== '', fn ($s) => $s->where(fn ($w) => $w
                ->where('sinv_number', 'like', "%{$q}%")
                ->orWhere('invoice_no', 'like', "%{$q}%")
                ->orWhereHas('supplier', fn ($p) => $p->where('name', 'like', "%{$q}%"))))
            ->when($from, fn ($s) => $s->whereDate('invoice_date', '>=', $from))
            ->when($to, fn ($s) => $s->whereDate('invoice_date', '<=', $to))
            ->orderByDesc('id')->limit(200)->get()
            ->map(fn (SupplierInvoice $inv) => [
                'id' => $inv->id,
                'number' => $inv->sinv_number,
                'invoice_no' => $inv->invoice_no,
                'supplier' => $inv->supplier?->name,
                'po' => $inv->order?->po_number,
                'invoice_date' => $inv->invoice_date?->toDateString(),
                'total' => (float) $inv->total,
                'paid' => (float) $inv->paid_total,
                'due' => $inv->balanceDue(),
                'status' => $inv->status,
                'items' => $inv->items_count,
                'confirmed_by' => $inv->confirmedBy?->name,
                'own_entry' => (int) $inv->created_by === (int) $request->user()->id,
                // Editable while unmatched/unconfirmed AND unpaid — the
                // service re-checks under the row lock.
                'editable' => in_array($inv->status, ['pending_match', 'matched', 'variance'], true)
                    && (float) $inv->paid_total <= 0.005,
                'match_detail' => $inv->status === 'variance' ? $inv->match_detail : null,
            ]);

        return Inertia::render('Procurement/SupplierInvoices', [
            'rows' => $rows,
            'filters' => ['status' => $status, 'q' => $q, 'from' => $from, 'to' => $to],
            'stats' => [
                'variance' => SupplierInvoice::where('status', 'variance')->count(),
                'matched' => SupplierInvoice::where('status', 'matched')->count(),
            ],
        ]);
    }

    public function invoiceForm(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('Procurement/SupplierInvoiceForm', [
            'suppliers' => Supplier::forBranch($user->branch_id)->where('active', true)
                ->orderBy('name')->get(['id', 'name', 'code']),
            'drugs' => $this->drugOptions($request),
            // POs a supplier bill could legitimately arrive against.
            'orders' => PurchaseOrder::with('items:id,purchase_order_id,drug_id,quantity,unit_price,received_qty')
                ->with('items.drug:id,name,strength,dosage_form_id', 'items.drug.dosageForm:id,name')
                ->whereIn('status', ['approved', 'sent', 'part_received', 'received'])
                ->orderByDesc('id')->limit(50)->get()
                ->map(fn (PurchaseOrder $po) => [
                    'id' => $po->id,
                    'number' => $po->po_number,
                    'supplier_id' => $po->supplier_id,
                    'items' => $po->items->map(fn ($i) => [
                        'id' => $i->id,
                        'drug_id' => $i->drug_id,
                        'drug' => $i->drug?->label(),
                        'quantity' => (float) $i->quantity,
                        'unit_price' => (float) $i->unit_price,
                        'received' => (float) $i->received_qty,
                    ])->all(),
                ]),
        ]);
    }

    public function storeInvoice(Request $request, ProcurementService $proc): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'supplier_id' => ['required', 'integer',
                Rule::exists('suppliers', 'id')->where('company_id', $user->company_id)],
            'purchase_order_id' => ['nullable', 'integer',
                Rule::exists('purchase_orders', 'id')->where('branch_id', $user->branch_id)],
            'invoice_no' => ['required', 'string', 'max:60',
                Rule::unique('supplier_invoices', 'invoice_no')
                    ->where('company_id', $user->company_id)
                    ->where('supplier_id', $request->input('supplier_id'))],
            'invoice_date' => ['required', 'date'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.purchase_order_item_id' => ['nullable', 'integer'],
            'items.*.drug_id' => ['required', 'integer',
                Rule::exists('drugs', 'id')->where('company_id', $user->company_id)],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999'],
            'items.*.unit_price' => ['required', 'numeric', 'gte:0', 'max:99999999'],
        ]);

        $supplier = Supplier::findOrFail($data['supplier_id']);
        $po = ! empty($data['purchase_order_id'])
            ? PurchaseOrder::findOrFail($data['purchase_order_id'])
            : null;

        $inv = $proc->enterInvoice($supplier, $data['invoice_no'], $data['invoice_date'],
            $po, $data['items'], $user);

        return to_route('procurement.invoices')
            ->with('success', "Invoice {$inv->sinv_number} entered — status {$inv->status}.");
    }

    /** The edit form for an UNPAID invoice — the same pickers as
     *  entry; saving re-runs the I-7 match. */
    public function editInvoice(Request $request, SupplierInvoice $supplierInvoice): Response
    {
        if (! in_array($supplierInvoice->status, ['pending_match', 'matched', 'variance'], true)
            || $supplierInvoice->payments()->where('status', 'posted')->exists()) {
            return to_route('procurement.invoices.show', $supplierInvoice)
                ->with('error', "Invoice {$supplierInvoice->sinv_number} is {$supplierInvoice->status} — only unpaid invoices can be edited.");
        }

        $supplierInvoice->load('items:id,supplier_invoice_id,purchase_order_item_id,drug_id,quantity,unit_price');
        $user = $request->user();

        return Inertia::render('Procurement/SupplierInvoiceForm', [
            'suppliers' => Supplier::forBranch($user->branch_id)->where('active', true)
                ->orderBy('name')->get(['id', 'name', 'code']),
            'drugs' => $this->drugOptions($request),
            'orders' => PurchaseOrder::with('items:id,purchase_order_id,drug_id,quantity,unit_price,received_qty')
                ->with('items.drug:id,name,strength,dosage_form_id', 'items.drug.dosageForm:id,name')
                ->whereIn('status', ['approved', 'sent', 'part_received', 'received'])
                ->orderByDesc('id')->limit(50)->get()
                ->map(fn (PurchaseOrder $po) => [
                    'id' => $po->id,
                    'number' => $po->po_number,
                    'supplier_id' => $po->supplier_id,
                    'items' => $po->items->map(fn ($i) => [
                        'id' => $i->id,
                        'drug_id' => $i->drug_id,
                        'drug' => $i->drug?->label(),
                        'quantity' => (float) $i->quantity,
                        'unit_price' => (float) $i->unit_price,
                        'received' => (float) $i->received_qty,
                    ])->all(),
                ]),
            'invoice' => [
                'id' => $supplierInvoice->id,
                'number' => $supplierInvoice->sinv_number,
                'supplier_id' => $supplierInvoice->supplier_id,
                'purchase_order_id' => $supplierInvoice->purchase_order_id,
                'invoice_no' => $supplierInvoice->invoice_no,
                'invoice_date' => $supplierInvoice->invoice_date?->toDateString(),
                'items' => $supplierInvoice->items->map(fn ($i) => [
                    'purchase_order_item_id' => $i->purchase_order_item_id,
                    'drug_id' => $i->drug_id,
                    'quantity' => (float) $i->quantity,
                    'unit_price' => (float) $i->unit_price,
                ])->all(),
            ],
        ]);
    }

    public function updateInvoice(Request $request, SupplierInvoice $supplierInvoice, ProcurementService $proc): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'supplier_id' => ['required', 'integer',
                Rule::exists('suppliers', 'id')->where('company_id', $user->company_id)],
            'purchase_order_id' => ['nullable', 'integer',
                Rule::exists('purchase_orders', 'id')->where('branch_id', $user->branch_id)],
            'invoice_no' => ['required', 'string', 'max:60',
                Rule::unique('supplier_invoices', 'invoice_no')
                    ->where('company_id', $user->company_id)
                    ->where('supplier_id', $request->input('supplier_id'))
                    ->ignore($supplierInvoice->id)],
            'invoice_date' => ['required', 'date'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.purchase_order_item_id' => ['nullable', 'integer'],
            'items.*.drug_id' => ['required', 'integer',
                Rule::exists('drugs', 'id')->where('company_id', $user->company_id)],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999'],
            'items.*.unit_price' => ['required', 'numeric', 'gte:0', 'max:99999999'],
        ]);

        $supplier = Supplier::findOrFail($data['supplier_id']);
        $po = ! empty($data['purchase_order_id'])
            ? PurchaseOrder::findOrFail($data['purchase_order_id'])
            : null;

        $inv = $proc->updateInvoice($supplierInvoice, $supplier, $po,
            $data['invoice_no'], $data['invoice_date'], $data['items'], $user);

        return to_route('procurement.invoices.show', $inv)
            ->with('success', "Invoice {$inv->sinv_number} updated — re-matched as {$inv->status}.");
    }

    public function cancelInvoice(Request $request, SupplierInvoice $supplierInvoice, ProcurementService $proc): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300']]);
        $proc->cancelInvoice($supplierInvoice, $data['reason'], $request->user());

        return back()->with('success', "Invoice {$supplierInvoice->sinv_number} cancelled.");
    }

    public function invoiceShow(Request $request, SupplierInvoice $supplierInvoice): Response
    {
        $user = $request->user();
        $supplierInvoice->load([
            'supplier:id,name,code,contact_person,phone',
            'order:id,po_number,status,total',
            'items.drug:id,name,strength,dosage_form_id', 'items.drug.dosageForm:id,name',
            'items.orderItem:id,quantity,unit_price',
            'payments' => fn ($q) => $q->orderByDesc('id'),
            'payments.paidBy:id,name', 'payments.reversedBy:id,name',
            'confirmedBy:id,name',
        ]);

        return Inertia::render('Procurement/SupplierInvoiceShow', [
            'invoice' => [
                'id' => $supplierInvoice->id,
                'number' => $supplierInvoice->sinv_number,
                'invoice_no' => $supplierInvoice->invoice_no,
                'invoice_date' => $supplierInvoice->invoice_date?->toDateString(),
                'supplier' => $supplierInvoice->supplier?->name,
                'supplier_detail' => $supplierInvoice->supplier ? [
                    'contact' => $supplierInvoice->supplier->contact_person,
                    'phone' => $supplierInvoice->supplier->phone,
                ] : null,
                'po' => $supplierInvoice->order?->po_number,
                'po_id' => $supplierInvoice->order?->id,
                'status' => $supplierInvoice->status,
                'total' => (float) $supplierInvoice->total,
                'paid' => (float) $supplierInvoice->paid_total,
                'due' => $supplierInvoice->balanceDue(),
                'confirmed_by' => $supplierInvoice->confirmedBy?->name,
                'match_detail' => $supplierInvoice->match_detail,
                'own_doc' => (int) $supplierInvoice->created_by === (int) $user->id,
                'editable' => in_array($supplierInvoice->status, ['pending_match', 'matched', 'variance'], true)
                    && ! $supplierInvoice->payments()->where('status', 'posted')->exists(),
                'created_at' => $supplierInvoice->created_at?->toDateTimeString(),
            ],
            'items' => $supplierInvoice->items->map(fn ($i) => [
                'id' => $i->id,
                'drug' => $i->drug?->label(),
                'quantity' => (float) $i->quantity,
                'unit_price' => (float) $i->unit_price,
                'line_total' => (float) $i->line_total,
                'match_status' => $i->match_status,
                'po_qty' => $i->orderItem ? (float) $i->orderItem->quantity : null,
                'po_price' => $i->orderItem ? (float) $i->orderItem->unit_price : null,
            ])->all(),
            'payments' => $supplierInvoice->payments->map(fn ($p) => [
                'id' => $p->id,
                'number' => $p->payment_number,
                'amount' => (float) $p->amount,
                'method' => $p->method,
                'reference' => $p->reference,
                'paid_by' => $p->paidBy?->name,
                'paid_at' => $p->paid_at?->toDateTimeString(),
                'status' => $p->status,
                'reversed_reason' => $p->reversed_reason,
                'reversed_by' => $p->reversedBy?->name,
                // Z-4 convenience flag — the service enforces too.
                'can_reverse' => $p->status === 'posted' && (int) $p->paid_by !== (int) $user->id,
            ])->all(),
            'paymentMethods' => SupplierPayment::METHODS,
            'referenceRequired' => SupplierPayment::REFERENCE_REQUIRED,
        ]);
    }

    public function payInvoice(Request $request, SupplierInvoice $supplierInvoice, ProcurementService $proc): RedirectResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0'],
            'method' => ['required', Rule::in(SupplierPayment::METHODS)],
            'reference' => [
                'nullable', 'string', 'max:60',
                Rule::requiredIf(fn () => in_array($request->input('method'), SupplierPayment::REFERENCE_REQUIRED, true)),
            ],
            'client_ref' => ['nullable', 'string', 'max:64'],
        ], [
            'reference.required' => 'A transaction reference is required for this payment method.',
        ]);

        $payment = $proc->payInvoice(
            $supplierInvoice, (float) $data['amount'], $data['method'],
            $data['reference'] ?? null, $data['client_ref'] ?? null, $request->user()
        );

        return back()->with('success', "Payment {$payment->payment_number} posted.");
    }

    public function reverseSupplierPayment(Request $request, SupplierPayment $supplierPayment, ProcurementService $proc): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300']]);
        $proc->reverseSupplierPayment($supplierPayment, $data['reason'], $request->user());

        return back()->with('success', "Payment {$supplierPayment->payment_number} reversed.");
    }

    public function confirmInvoice(Request $request, SupplierInvoice $supplierInvoice, ProcurementService $proc): RedirectResponse
    {
        $proc->confirmVariance($supplierInvoice, $request->user());

        return back()->with('success', "Invoice {$supplierInvoice->sinv_number} variance confirmed — cleared for payment.");
    }

    // ==================== props helpers ====================

    /** I-9 — the actor's assigned stores in this branch (any type). */
    protected function assignedStores(Request $request): array
    {
        return \App\Models\Store::forBranch($request->user()->branch_id)
            ->where('active', true)
            ->whereHas('assignedUsers', fn ($s) => $s->where('users.id', $request->user()->id))
            ->orderBy('display_order')->orderBy('id')
            ->get(['id', 'code', 'name', 'store_type'])->all();
    }

    /** Drug dropdown feed — label() composes name+strength+form;
     *  cost_price rides along so order/invoice lines can pre-fill
     *  the agreed price from the catalogue reference (still editable). */
    protected function drugOptions(Request $request): array
    {
        return Drug::forBranch($request->user()->branch_id)->where('active', true)
            ->with('dosageForm:id,name')->orderBy('name')->limit(500)->get()
            ->map(fn (Drug $d) => [
                'id' => $d->id,
                'label' => $d->label(),
                'cost_price' => $d->cost_price !== null ? (float) $d->cost_price : null,
            ])
            ->all();
    }
}
