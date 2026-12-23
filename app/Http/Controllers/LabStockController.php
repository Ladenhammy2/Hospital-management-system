<?php

namespace App\Http\Controllers;

use App\Models\LabReagent;
use App\Models\LabStockMovement;
use App\Models\UnitOfMeasure;
use App\Services\AuditLogger;
use App\Services\LabStockService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B6.12 — Lab Stock / Reagent Consumption: the bench's consumable
 *  ledger. Balances are derived from movements (I-1); the page lists
 *  reagents with on-hand + low-stock flags, posts movements
 *  (receipt / FEFO usage / reasoned adjustment) and manages the
 *  reagent list itself. */
class LabStockController extends Controller
{
    public function index(Request $request, LabStockService $service): Response
    {
        AuditLogger::record('view', null, module: 'laboratory', pageKey: 'B6.12',
            reason: 'Lab stock viewed');

        $reagents = LabReagent::query()
            ->with(['unit:id,name'])
            ->orderBy('name')
            ->get()
            ->map(function (LabReagent $r) use ($service) {
                $batches = $service->batchBalances($r);
                $balance = (float) $r->movements()->sum('quantity');

                return [
                    'id' => $r->id,
                    'code' => $r->code,
                    'name' => $r->name,
                    'unit' => $r->unit?->name,
                    'balance' => $balance,
                    'reorder_level' => $r->reorder_level !== null ? (float) $r->reorder_level : null,
                    'low' => $r->reorder_level !== null && $balance <= (float) $r->reorder_level,
                    'active' => (bool) $r->active,
                    'batches' => array_map(fn ($b) => [
                        'batch_no' => $b['batch_no'],
                        'qty' => $b['qty'],
                        'expires_at' => $b['expires_at']
                            ? \Carbon\Carbon::parse($b['expires_at'])->format('d/m/Y') : null,
                        'expired' => $b['expires_at'] !== null
                            && \Carbon\Carbon::parse($b['expires_at'])->isPast(),
                        'expiring' => $b['expires_at'] !== null
                            && ! \Carbon\Carbon::parse($b['expires_at'])->isPast()
                            && \Carbon\Carbon::parse($b['expires_at'])->lte(now()->addDays(30)),
                    ], $batches),
                ];
            })->all();

        // The movement ledger takes an optional window; no dates =
        // the latest 100. The reagent list is current state.
        $from = $request->date('from')?->toDateString();
        $to = $request->date('to')?->toDateString();
        if ($from && $to && $to < $from) {
            [$from, $to] = [$to, $from];
        }

        $movements = LabStockMovement::query()
            ->when($from, fn ($q) => $q->whereDate('created_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('created_at', '<=', $to))
            ->with(['reagent:id,name,code,unit_of_measure_id', 'reagent.unit:id,name', 'createdBy:id,name'])
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (LabStockMovement $m) => [
                'id' => $m->id,
                'at' => $m->created_at?->format('d/m/Y H:i'),
                'reagent' => $m->reagent?->name,
                'type' => $m->type,
                'quantity' => (float) $m->quantity,
                'unit' => $m->reagent?->unit?->name,
                'batch_no' => $m->batch_no,
                'expires_at' => $m->expires_at?->format('d/m/Y'),
                'reason' => $m->reason,
                'by' => $m->createdBy?->name,
            ])->all();

        return Inertia::render('Laboratory/Stock', [
            'reagents' => $reagents,
            'movements' => $movements,
            'unitOptions' => UnitOfMeasure::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            'stats' => [
                'reagents' => count($reagents),
                'low' => collect($reagents)->where('low', true)->count(),
                'moves_today' => LabStockMovement::query()->whereDate('created_at', now()->toDateString())->count(),
            ],
            'filters' => ['from' => $from, 'to' => $to],
        ]);
    }

    /** The reagent list itself — master-lite on the same page. */
    public function storeReagent(Request $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'code' => ['required', 'string', 'max:30',
                Rule::unique('lab_reagents', 'code')->where('branch_id', $user->branch_id)],
            'name' => ['required', 'string', 'max:120'],
            'unit_of_measure_id' => ['nullable', 'integer',
                Rule::exists('units_of_measure', 'id')->where('company_id', $user->company_id)],
            'reorder_level' => ['nullable', 'numeric', 'min:0'],
        ]);

        $reagent = LabReagent::create([
            'code' => strtoupper(trim($data['code'])),
            'name' => trim($data['name']),
            'unit_of_measure_id' => $data['unit_of_measure_id'] ?? null,
            'reorder_level' => $data['reorder_level'] ?? null,
            'active' => true,
        ]);

        AuditLogger::record('create', $reagent,
            new: ['code' => $reagent->code, 'name' => $reagent->name],
            module: 'laboratory', pageKey: 'B6.12', reason: "Reagent {$reagent->name} added");

        return back()->with('success', "Reagent {$reagent->name} added — post a receipt to stock it.");
    }

    public function updateReagent(LabReagent $reagent, Request $request): RedirectResponse
    {
        abort_unless(LabReagent::whereKey($reagent->id)->exists(), 404);

        $user = $request->user();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'unit_of_measure_id' => ['nullable', 'integer',
                Rule::exists('units_of_measure', 'id')->where('company_id', $user->company_id)],
            'reorder_level' => ['nullable', 'numeric', 'min:0'],
            'active' => ['boolean'],
        ]);

        $old = $reagent->only(['name', 'unit_of_measure_id', 'reorder_level', 'active']);
        $reagent->update([
            'name' => trim($data['name']),
            'unit_of_measure_id' => $data['unit_of_measure_id'] ?? null,
            'reorder_level' => $data['reorder_level'] ?? null,
            'active' => (bool) ($data['active'] ?? true),
        ]);

        AuditLogger::record('update', $reagent, old: $old,
            new: $reagent->only(['name', 'unit_of_measure_id', 'reorder_level', 'active']),
            module: 'laboratory', pageKey: 'B6.12', reason: "Reagent {$reagent->name} updated");

        return back()->with('success', 'Reagent updated.');
    }

    public function storeMovement(Request $request, LabStockService $service): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'lab_reagent_id' => ['required', 'integer',
                Rule::exists('lab_reagents', 'id')->where('branch_id', $user->branch_id)->where('active', true)],
            'type' => ['required', Rule::in(LabStockMovement::TYPES)],
            'quantity' => ['required', 'numeric', 'gt:0'],
            'direction' => ['nullable', Rule::in(['in', 'out'])],
            'batch_no' => ['nullable', 'string', 'max:60'],
            'expires_at' => ['nullable', 'date'],
            'reason' => ['nullable', 'string', 'max:300'],
        ]);

        $reagent = LabReagent::find($data['lab_reagent_id']);

        try {
            $service->move($reagent, $data, $user);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "{$reagent->name} — {$data['type']} posted.");
    }
}
