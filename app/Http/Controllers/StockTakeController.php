<?php

namespace App\Http\Controllers;

use App\Models\StockAdjustmentReason;
use App\Models\StockTake;
use App\Models\Store;
use App\Services\StockTakeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** B10.10 — stock take / physical count. Thin per K-4: all writes go
 *  through StockTakeService; the controller validates shapes, resolves
 *  the actor's I-9 assigned stores, and maps page props. */
class StockTakeController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        $status = $request->string('status')->toString();

        $rows = StockTake::with('store:id,code,name', 'submittedBy:id,name', 'approvedBy:id,name')
            ->whereHas('store.assignedUsers', fn ($s) => $s->where('users.id', $user->id))
            ->when(in_array($status, StockTake::STATUSES, true), fn ($q) => $q->where('status', $status))
            ->orderByDesc('id')->limit(200)
            ->get()
            ->map(fn (StockTake $t) => [
                'id' => $t->id,
                'number' => $t->take_number,
                'store' => $t->store?->name,
                'status' => $t->status,
                'lines' => $t->items()->count(),
                'variance_lines' => $t->varianceLines(),
                'submitted_by' => $t->submittedBy?->name,
                'approved_by' => $t->approvedBy?->name,
                'created_at' => $t->created_at?->toDateTimeString(),
            ]);

        return Inertia::render('StockTakes/Index', [
            'rows' => $rows,
            'filters' => ['status' => $status],
            'stores' => $this->assignedStores($request),
            'stats' => [
                'active' => StockTake::whereIn('status', StockTake::ACTIVE)->count(),
                'awaiting_approval' => StockTake::where('status', 'submitted')->count(),
            ],
        ]);
    }

    public function store(Request $request, StockTakeService $svc): RedirectResponse
    {
        $data = $request->validate([
            'store_id' => ['required', 'integer', 'exists:stores,id'],
            'note' => ['nullable', 'string', 'max:300'],
        ]);

        // I-9 — the picker only offered assigned stores; re-verify anyway.
        $store = Store::forBranch($request->user()->branch_id)
            ->whereKey($data['store_id'])->firstOrFail();
        abort_unless($store->hasAssignedUser($request->user()), 404);

        $take = $svc->createTake($store, $data['note'] ?? null, $request->user());

        return to_route('stock-takes.show', $take)
            ->with('success', "Stock take {$take->take_number} opened — count every line.");
    }

    public function show(Request $request, StockTake $stockTake): Response
    {
        $user = $request->user();
        // I-9 — the count sheet is store-scoped.
        abort_unless($stockTake->store->hasAssignedUser($user), 404);

        $stockTake->load([
            'store:id,code,name',
            'items' => fn ($q) => $q->orderBy('id'),
            'items.drug:id,name,strength,dosage_form_id',
            'items.drug.dosageForm:id,name',
            'submittedBy:id,name', 'approvedBy:id,name',
            'cancelledBy:id,name', 'adjustmentReason:id,name,requires_approval',
            'createdBy:id,name',
        ]);

        return Inertia::render('StockTakes/Show', [
            'take' => [
                'id' => $stockTake->id,
                'number' => $stockTake->take_number,
                'status' => $stockTake->status,
                'store' => $stockTake->store?->name,
                'note' => $stockTake->note,
                'reason' => $stockTake->adjustmentReason?->name,
                'submitted_by' => $stockTake->submittedBy?->name,
                'submitted_at' => $stockTake->submitted_at?->toDateTimeString(),
                'approved_by' => $stockTake->approvedBy?->name,
                'approved_at' => $stockTake->approved_at?->toDateTimeString(),
                'cancelled_by' => $stockTake->cancelledBy?->name,
                'cancel_reason' => $stockTake->cancel_reason,
                'created_by' => $stockTake->createdBy?->name,
                'created_at' => $stockTake->created_at?->toDateTimeString(),
                // Z-4 convenience flag — the service enforces it too.
                'own_submission' => (int) $stockTake->submitted_by === (int) $user->id,
            ],
            'lines' => $stockTake->items->map(fn ($i) => [
                'id' => $i->id,
                'drug' => $i->drug?->label() ?? '—',
                'controlled' => (bool) ($i->drug?->controlled ?? false),
                'batch' => $i->batch_no,
                'expires_at' => $i->expires_at?->toDateString(),
                'system' => (float) $i->system_qty,
                'counted' => $i->counted_qty !== null ? (float) $i->counted_qty : null,
                'variance' => $i->variance_qty !== null ? (float) $i->variance_qty : null,
                'posted' => (bool) $i->posted,
                'found' => (float) $i->system_qty === 0.0 && $i->pharmacy_batch_id === null,
            ])->all(),
            'reasons' => StockAdjustmentReason::where('active', true)
                ->orderBy('name')->get(['id', 'name', 'requires_approval']),
            // Found-stock picker — same capped dropdown feed as the
            // procurement forms (drugOptions idiom).
            'drugs' => \App\Models\Drug::forBranch($user->branch_id)
                ->where('active', true)->with('dosageForm:id,name')
                ->orderBy('name')->limit(500)->get()
                ->map(fn ($d) => ['id' => $d->id, 'label' => $d->label()]),
        ]);
    }

    public function count(Request $request, StockTake $stockTake, StockTakeService $svc): RedirectResponse
    {
        $data = $request->validate([
            'counts' => ['required', 'array'],
            'counts.*' => ['nullable', 'numeric', 'gte:0'],
            'found' => ['nullable', 'array'],
            'found.*.drug_id' => ['required', 'integer'],
            'found.*.batch_no' => ['required', 'string', 'max:60'],
            'found.*.expires_at' => ['nullable', 'date'],
            'found.*.counted' => ['required', 'numeric', 'gte:0'],
        ]);

        $svc->recordCounts($stockTake, $data['counts'], $data['found'] ?? [], $request->user());

        return back()->with('success', 'Count sheet saved.');
    }

    public function submit(Request $request, StockTake $stockTake, StockTakeService $svc): RedirectResponse
    {
        $data = $request->validate([
            'adjustment_reason_id' => ['required', 'integer', 'exists:stock_adjustment_reasons,id'],
        ]);

        $take = $svc->submitTake($stockTake, (int) $data['adjustment_reason_id'], $request->user());

        return back()->with('success', "Count submitted — {$take->varianceLines()} variance line(s) awaiting approval.");
    }

    public function approve(Request $request, StockTake $stockTake, StockTakeService $svc): RedirectResponse
    {
        $svc->approveTake($stockTake, $request->user());

        return back()->with('success', "Stock take {$stockTake->take_number} approved — variances posted.");
    }

    public function cancel(Request $request, StockTake $stockTake, StockTakeService $svc): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300']]);

        $svc->cancelTake($stockTake, $data['reason'], $request->user());

        return back()->with('success', "Stock take {$stockTake->take_number} cancelled.");
    }

    /** The actor's I-9 assigned stores (for the open-take picker). */
    protected function assignedStores(Request $request): array
    {
        return Store::forBranch($request->user()->branch_id)
            ->where('active', true)
            ->whereHas('assignedUsers', fn ($s) => $s->where('users.id', $request->user()->id))
            ->orderBy('display_order')->orderBy('id')
            ->get(['id', 'code', 'name', 'store_type'])
            ->all();
    }
}
