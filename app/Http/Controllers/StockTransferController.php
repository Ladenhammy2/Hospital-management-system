<?php

namespace App\Http\Controllers;

use App\Models\Drug;
use App\Models\StockAdjustmentReason;
use App\Models\StockTransfer;
use App\Models\Store;
use App\Models\User;
use App\Services\StockTransferService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** B10.7 — transfer worklist + forms. Thin (K-4): all rules live in
 *  StockTransferService; here we scope the feed to the actor's
 *  assigned stores, validate shapes with company-scoped exists rules,
 *  and map props. */
class StockTransferController extends Controller
{
    /** Transfers touching any of the actor's assigned stores — outgoing
     *  from source, incoming to destination. */
    public function index(Request $request): Response
    {
        $storeIds = $request->user()->assignedStores()->pluck('stores.id');
        $from = $request->date('from')?->toDateString();
        $to = $request->date('to')?->toDateString();
        if ($from && $to && $to < $from) {
            [$from, $to] = [$to, $from];
        }

        $transfers = StockTransfer::with(['sourceStore:id,code,name', 'destinationStore:id,code,name',
            'items:id,stock_transfer_id,drug_id,qty_requested,qty_dispatched,qty_received',
            'createdBy:id,name', 'dispatchedBy:id,name', 'receivedBy:id,name'])
            ->where(fn ($q) => $q->whereIn('source_store_id', $storeIds)
                ->orWhereIn('destination_store_id', $storeIds))
            ->when($from, fn ($s) => $s->whereDate('created_at', '>=', $from))
            ->when($to, fn ($s) => $s->whereDate('created_at', '<=', $to))
            ->orderByDesc('id')->limit(200)->get()
            ->map(fn (StockTransfer $t) => [
                'id' => $t->id,
                'number' => $t->trn_number,
                'source' => $t->sourceStore?->name,
                'destination' => $t->destinationStore?->name,
                'status' => $t->status,
                'lines' => $t->items->count(),
                'requested_qty' => (float) $t->items->sum('qty_requested'),
                'created_by' => $t->createdBy?->name,
                'dispatched_by' => $t->dispatchedBy?->name,
                'received_by' => $t->receivedBy?->name,
                'created_at' => $t->created_at?->toDateTimeString(),
                'direction' => $storeIds->contains($t->destination_store_id) && ! $storeIds->contains($t->source_store_id)
                    ? 'in' : 'out',
            ]);

        return Inertia::render('Transfers/Index', [
            'transfers' => $transfers,
            'filters' => ['from' => $from, 'to' => $to],
        ]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('Transfers/Form', [
            'sourceStores' => $this->assignedStores($request),
            'destinations' => Store::where('active', true)
                ->orderBy('display_order')->orderBy('id')
                ->get(['id', 'code', 'name', 'store_type']),
            'drugs' => $this->drugOptions($request),
        ]);
    }

    public function store(Request $request, StockTransferService $svc): RedirectResponse
    {
        $data = $request->validate([
            'source_store_id' => ['required', Rule::exists('stores', 'id')
                ->where('company_id', $request->user()->company_id)],
            'destination_store_id' => ['required', 'different:source_store_id',
                Rule::exists('stores', 'id')->where('company_id', $request->user()->company_id)],
            'note' => 'nullable|string|max:500',
            'items' => 'required|array|min:1',
            'items.*.drug_id' => ['required', Rule::exists('drugs', 'id')
                ->where('company_id', $request->user()->company_id)],
            'items.*.quantity' => 'required|numeric|gt:0',
        ]);

        $transfer = $svc->createTransfer(
            Store::findOrFail($data['source_store_id']),
            Store::findOrFail($data['destination_store_id']),
            $data['items'], $data['note'] ?? null, $request->user());

        return to_route('transfers.index')
            ->with('success', "Transfer {$transfer->trn_number} drafted.");
    }

    public function show(Request $request, StockTransfer $stockTransfer): Response
    {
        $user = $request->user();
        $stockTransfer->load(['sourceStore:id,code,name', 'destinationStore:id,code,name',
            'items.drug:id,name,strength,dosage_form_id', 'items.drug.dosageForm:id,name',
            'items.legs.shortageReason:id,name',
            'createdBy:id,name', 'dispatchedBy:id,name', 'receivedBy:id,name']);

        $myStores = $user->assignedStores()->pluck('stores.id');

        // Strict I-9 — a transfer is the business of its two stores;
        // an uninvolved user gets a 404, not a peek.
        abort_unless(
            $myStores->contains($stockTransfer->source_store_id)
            || $myStores->contains($stockTransfer->destination_store_id), 404);

        return Inertia::render('Transfers/Show', [
            'transfer' => [
                'id' => $stockTransfer->id,
                'number' => $stockTransfer->trn_number,
                'status' => $stockTransfer->status,
                'note' => $stockTransfer->note,
                'source' => $stockTransfer->sourceStore?->name,
                'destination' => $stockTransfer->destinationStore?->name,
                'created_by' => $stockTransfer->createdBy?->name,
                'dispatched_by' => $stockTransfer->dispatchedBy?->name,
                'received_by' => $stockTransfer->receivedBy?->name,
                'dispatched_at' => $stockTransfer->dispatched_at?->toDateTimeString(),
                'received_at' => $stockTransfer->received_at?->toDateTimeString(),
                'cancel_reason' => $stockTransfer->cancel_reason,
                'own_dispatch' => (int) $stockTransfer->dispatched_by === (int) $user->id,
                'can_dispatch' => $myStores->contains($stockTransfer->source_store_id),
                'can_receive' => $myStores->contains($stockTransfer->destination_store_id),
                'can_cancel' => $myStores->contains($stockTransfer->source_store_id),
                'created_at' => $stockTransfer->created_at?->toDateTimeString(),
            ],
            'items' => $stockTransfer->items->map(fn ($i) => [
                'id' => $i->id,
                'drug' => $i->drug?->label(),
                'controlled' => (bool) $i->drug?->controlled,
                'requested' => (float) $i->qty_requested,
                'dispatched' => (float) $i->qty_dispatched,
                'received' => (float) $i->qty_received,
                'legs' => $i->legs->map(fn ($l) => [
                    'id' => $l->id,
                    'batch_no' => $l->batch_no,
                    'expires_at' => $l->expires_at?->toDateString(),
                    'qty_dispatched' => (float) $l->qty_dispatched,
                    'qty_received' => (float) $l->qty_received,
                    'shortage_reason' => $l->shortageReason?->name,
                ]),
            ]),
            'shortageReasons' => StockAdjustmentReason::forBranch($user->branch_id)
                ->where('active', true)->orderBy('name')
                ->get(['id', 'name', 'requires_approval']),
            'approverOptions' => User::where('company_id', $user->company_id)
                ->where('status', User::STATUS_ACTIVE)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function dispatch(StockTransfer $stockTransfer, StockTransferService $svc): RedirectResponse
    {
        $t = $svc->dispatchTransfer($stockTransfer, request()->user());

        return back()->with('success', "{$t->trn_number} dispatched — stock left the source store.");
    }

    public function receive(Request $request, StockTransfer $stockTransfer, StockTransferService $svc): RedirectResponse
    {
        $data = $request->validate([
            'legs' => 'nullable|array',
            'legs.*' => 'numeric|min:0',
            'shortage_reason_id' => ['nullable', Rule::exists('stock_adjustment_reasons', 'id')
                ->where('company_id', $request->user()->company_id)],
            'approver_id' => ['nullable', Rule::exists('users', 'id')
                ->where('company_id', $request->user()->company_id)],
        ]);

        $t = $svc->receiveTransfer($stockTransfer, $data['legs'] ?? [],
            isset($data['shortage_reason_id']) ? (int) $data['shortage_reason_id'] : null,
            isset($data['approver_id']) ? (int) $data['approver_id'] : null,
            $request->user());

        return back()->with('success', "{$t->trn_number} {$t->status} at destination.");
    }

    public function cancel(Request $request, StockTransfer $stockTransfer, StockTransferService $svc): RedirectResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:300']);
        $t = $svc->cancelTransfer($stockTransfer, $data['reason'], $request->user());

        return back()->with('success', "{$t->trn_number} cancelled.");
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

    protected function drugOptions(Request $request): array
    {
        return Drug::forBranch($request->user()->branch_id)->where('active', true)
            ->with('dosageForm:id,name')->orderBy('name')->limit(500)->get()
            ->map(fn (Drug $d) => ['id' => $d->id, 'label' => $d->label()])
            ->all();
    }
}
