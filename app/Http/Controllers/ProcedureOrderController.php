<?php

namespace App\Http\Controllers;

use App\Models\Procedure;
use App\Models\ProcedureOrder;
use App\Models\ProcedureOrderItem;
use App\Models\Visit;
use App\Services\AuditLogger;
use App\Services\ProcedureOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** B5.9 — procedure order entry: the catalogue feed + requisition
 *  writes. The order list rides inside the B5.2 chart payload like
 *  labs and imaging. */
class ProcedureOrderController extends Controller
{
    /** Catalogue picker feed — active, this facility's, with the
     *  category + theatre/consent flags so the order preview shows
     *  where it runs and what paperwork follows. */
    public function searchProcedures(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json([]);
        }

        AuditLogger::record('view', null, module: 'consultations', pageKey: 'B5.9',
            reason: 'Procedure catalogue search: '.mb_substr($q, 0, 60));

        $rows = Procedure::query()
            ->where('active', true)
            ->forBranch($request->user()->branch_id)
            ->where(fn ($s) => $s->where('name', 'like', "%{$q}%")
                ->orWhere('code', 'like', "%{$q}%")
                ->orWhere('description', 'like', "%{$q}%"))
            ->orderBy('name')
            ->limit(15)
            ->get(['id', 'name', 'code', 'category', 'theatre_required', 'consent_required', 'duration_minutes', 'price']);

        return response()->json($rows->map(fn ($p) => [
            'id' => $p->id,
            'name' => $p->name,
            'code' => $p->code,
            'category' => $p->category,
            'theatre' => $p->theatre_required,
            'consent' => $p->consent_required,
            'duration' => $p->duration_minutes,
            'price' => $p->price !== null ? (float) $p->price : null,
        ])->all());
    }

    public function store(Visit $visit, Request $request, ProcedureOrderService $service): RedirectResponse
    {
        // Bindings resolve pre-tenant-context — re-verify (S-7).
        abort_unless(Visit::whereKey($visit->id)->exists(), 404);

        $company = $request->user()->company_id;
        $data = $request->validate([
            'priority' => ['required', Rule::in(ProcedureOrder::PRIORITIES)],
            'requested_for' => ['nullable', 'date'],
            'clinical_note' => ['nullable', 'string', 'max:500'],
            'procedures' => ['required', 'array', 'min:1', 'max:30'],
            'procedures.*.procedure_id' => ['required', 'integer',
                Rule::exists('procedures', 'id')->where('company_id', $company)->where('active', true)],
            'procedures.*.site' => ['nullable', 'string', 'max:100'],
            'procedures.*.anesthesia' => ['nullable', Rule::in(ProcedureOrderItem::ANESTHESIA)],
            'procedures.*.diagnosis_id' => ['nullable', 'integer',
                Rule::exists('diagnoses', 'id')->where('company_id', $company)],
        ]);

        $encounter = $visit->currentEncounter();
        if (! $encounter?->isOpen()) {
            return back()->withErrors(['procedures' => 'No open encounter — start the consultation first.']);
        }

        try {
            $order = $service->create($encounter, $request->user(), $data);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        $needsConsent = $order->items->contains(fn ($i) => $i->procedure?->consent_required);
        $stat = $order->priority === 'stat' ? ' — STAT' : '';
        $warn = $needsConsent ? ' — consent required before the room proceeds' : '';

        return back()->with('success', "Procedure order #{$order->id} sent ({$order->items->count()} procedure(s)){$stat}{$warn}.");
    }

    public function cancelItem(Visit $visit, ProcedureOrderItem $item, Request $request, ProcedureOrderService $service): RedirectResponse
    {
        $this->abortIfOffVisit($visit, $item->order);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:300']]);

        try {
            $service->cancelItem($item, $request->user(), $data['reason'] ?? null);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Procedure removed from the order.');
    }

    public function cancel(Visit $visit, ProcedureOrder $order, Request $request, ProcedureOrderService $service): RedirectResponse
    {
        $this->abortIfOffVisit($visit, $order);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:300']]);

        try {
            $service->cancelOrder($order, $request->user(), $data['reason'] ?? null);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Procedure order cancelled — the room will not schedule it.');
    }

    /** Parentage + tenant re-verify — bindings resolve
     *  pre-tenant-context (S-7/Z-1). */
    protected function abortIfOffVisit(Visit $visit, ?ProcedureOrder $order): void
    {
        abort_unless(
            $order
            && $order->encounter?->visit_id === $visit->id
            && Visit::whereKey($visit->id)->exists()
            && ProcedureOrder::whereKey($order->id)->exists(),
            404
        );
    }
}
