<?php

namespace App\Http\Controllers;

use App\Models\Drug;
use App\Models\Procedure;
use App\Models\ProcedureConsumable;
use App\Models\ProcedureOrderItem;
use App\Services\AuditLogger;
use App\Services\ProcedureConsumableService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B4.10 — consumable kits + usage. The kit map lives behind its own
 *  page (`/procedure-room/kits`) — procedures get a consumables kit the
 *  complete dialog pre-fills from; usage corrections post to
 *  `/procedure-room/items/{item}/materials`. Every binding is
 *  re-verified post-tenant (S-7); writes audit old→new under module
 *  `procedures` (U-1). */
class ProcedureConsumableController extends Controller
{
    public function __construct(protected ProcedureConsumableService $service)
    {
    }

    /** Kit index — procedures with their kit sizes. */
    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'procedures', pageKey: 'B4.10',
            reason: 'Opened the consumable-kit desk');

        $rows = Procedure::forBranch($request->user()->branch_id)
            ->where('active', true)
            ->withCount(['consumables as kit_size' => fn ($q) => $q->where('active', true)])
            ->orderBy('category')->orderBy('name')
            ->get(['id', 'name', 'code', 'category', 'price']);

        return Inertia::render('Procedures/Kits', [
            'procedures' => $rows->map(fn ($p) => [
                'id' => $p->id,
                'name' => $p->name,
                'code' => $p->code,
                'category' => $p->category,
                'kit_size' => (int) $p->kit_size,
            ]),
        ]);
    }

    /** Kit detail — one procedure's consumable lines + the consumable
     *  catalogue feed for the add-row picker. */
    public function show(Procedure $procedure, Request $request): Response
    {
        abort_unless(Procedure::whereKey($procedure->id)->exists(), 404);   // S-7
        AuditLogger::record('view', $procedure, module: 'procedures', pageKey: 'B4.10',
            reason: "Opened the consumable kit for {$procedure->name}");

        return Inertia::render('Procedures/Kit', [
            'procedure' => [
                'id' => $procedure->id,
                'name' => $procedure->name,
                'code' => $procedure->code,
                'category' => $procedure->category,
            ],
            'kit' => $procedure->consumables()
                ->with('drug:id,name,strength,dosage_form_id,is_consumable')
                ->with('drug.dosageForm:id,name')
                ->orderBy('sort_order')->orderBy('id')->get()
                ->map(fn ($c) => [
                    'id' => $c->id,
                    'drug_id' => $c->drug_id,
                    'drug' => $c->drug?->label(),
                    'default_qty' => (float) $c->default_qty,
                    'unit' => $c->unit_label,
                    'required' => (bool) $c->required,
                    'billable' => (bool) $c->billable,
                    'active' => (bool) $c->active,
                ])->all(),
            'consumableOptions' => $this->consumableOptions($request),
        ]);
    }

    /** Add a kit line. */
    public function storeItem(Procedure $procedure, Request $request): RedirectResponse
    {
        abort_unless(Procedure::whereKey($procedure->id)->exists(), 404);   // S-7
        $companyId = $request->user()->company_id;
        $data = $request->validate([
            'drug_id' => ['required', 'integer',
                Rule::exists('drugs', 'id')->where('company_id', $companyId)
                    ->where('is_consumable', true)->where('active', true)],
            'default_qty' => ['required', 'numeric', 'min:0.001', 'max:9999'],
            'unit_label' => ['nullable', 'string', 'max:20'],
            'required' => ['boolean'],
            'billable' => ['boolean'],
        ]);

        // Unique (procedure, drug) — an inactive row reactivates rather
        // than duplicating.
        $line = $procedure->consumables()->where('drug_id', $data['drug_id'])->first();
        if ($line) {
            $old = $line->only(['default_qty', 'unit_label', 'required', 'billable', 'active']);
            $line->update([
                'default_qty' => $data['default_qty'],
                'unit_label' => $data['unit_label'] ?? $line->unit_label,
                'required' => (bool) ($data['required'] ?? false),
                'billable' => (bool) ($data['billable'] ?? true),
                'active' => true,
            ]);
            AuditLogger::record('update', $line, old: $old,
                new: $line->only(['default_qty', 'unit_label', 'required', 'billable', 'active']),
                module: 'procedures', pageKey: 'B4.10',
                reason: "Kit line refreshed on {$procedure->name}");

            return back()->with('success', 'Kit line updated.');
        }

        $line = $procedure->consumables()->create([
            'drug_id' => $data['drug_id'],
            'default_qty' => $data['default_qty'],
            'unit_label' => $data['unit_label'] ?? null,
            'required' => (bool) ($data['required'] ?? false),
            'billable' => (bool) ($data['billable'] ?? true),
            'sort_order' => ($procedure->consumables()->max('sort_order') ?? 0) + 1,
        ]);
        AuditLogger::record('create', $line,
            new: $line->only(['drug_id', 'default_qty', 'unit_label', 'required', 'billable']),
            module: 'procedures', pageKey: 'B4.10',
            reason: "Kit line added to {$procedure->name}");

        return back()->with('success', 'Kit line added.');
    }

    /** Edit a kit line (qty / unit / required / reactivate). */
    public function updateItem(ProcedureConsumable $kit, Request $request): RedirectResponse
    {
        abort_unless(ProcedureConsumable::whereKey($kit->id)->exists(), 404);   // S-7
        $data = $request->validate([
            'default_qty' => ['required', 'numeric', 'min:0.001', 'max:9999'],
            'unit_label' => ['nullable', 'string', 'max:20'],
            'required' => ['boolean'],
            'billable' => ['boolean'],
        ]);

        $old = $kit->only(['default_qty', 'unit_label', 'required', 'billable']);
        $kit->update([
            'default_qty' => $data['default_qty'],
            'unit_label' => $data['unit_label'] ?? $kit->unit_label,
            'required' => (bool) ($data['required'] ?? false),
            'billable' => (bool) ($data['billable'] ?? true),
        ]);
        AuditLogger::record('update', $kit, old: $old,
            new: $kit->only(['default_qty', 'unit_label', 'required', 'billable']),
            module: 'procedures', pageKey: 'B4.10',
            reason: 'Kit line updated');

        return back()->with('success', 'Kit line updated.');
    }

    /** Remove a kit line — soft delete (D-7). */
    public function destroyItem(ProcedureConsumable $kit, Request $request): RedirectResponse
    {
        abort_unless(ProcedureConsumable::whereKey($kit->id)->exists(), 404);   // S-7
        $old = $kit->only(['drug_id', 'default_qty', 'active']);
        $kit->update(['active' => false]);
        $kit->delete();
        AuditLogger::record('delete', $kit, old: $old,
            module: 'procedures', pageKey: 'B4.10',
            reason: 'Kit line removed');

        return back()->with('success', 'Kit line removed.');
    }

    /** Consumable-drug search — the add-row picker's feed (B4.10.view). */
    public function searchConsumables(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        $rows = Drug::forBranch($request->user()->branch_id)
            ->where('is_consumable', true)->where('active', true)
            ->when($q !== '', fn ($s) => $s->where(fn ($w) => $w
                ->where('name', 'like', "%{$q}%")->orWhere('code', 'like', "%{$q}%")))
            ->orderBy('name')->limit(20)
            ->get(['id', 'name', 'code', 'strength', 'dosage_form_id']);

        return response()->json($rows->map(fn ($d) => [
            'id' => $d->id, 'label' => $d->label(), 'code' => $d->code,
        ])->all());
    }

    /** Issuable batches for a consumable on an item's store — the
     *  manual-pick override's feed (FEFO order, I-2). */
    public function consumableBatches(ProcedureOrderItem $item, Drug $drug, Request $request)
    {
        abort_unless(ProcedureOrderItem::whereKey($item->id)->exists(), 404);   // S-7
        abort_unless(Drug::forBranch($request->user()->branch_id)
            ->where('is_consumable', true)->whereKey($drug->id)->exists(), 404);

        $store = $this->service->storeFor($item);
        if (! $store) {
            return response()->json(['store' => null, 'batches' => []]);
        }

        $batches = collect(app(\App\Services\PharmacyStockService::class)->batchBalances($store, $drug))
            ->map(fn ($b) => [
                'id' => $b->id,
                'batch_no' => $b->batch_no,
                'qty' => (float) $b->qty,
                'expires_at' => $b->expires_at?->toDateString(),
                'issuable' => $b->isIssuable(),
            ])->values();

        return response()->json(['store' => $store->name, 'batches' => $batches]);
    }

    /** Record/overwrite materials on a done (not yet documented) item —
     *  the record desk's correction path; the service posts the delta. */
    public function recordMaterials(ProcedureOrderItem $item, Request $request): RedirectResponse
    {
        abort_unless(ProcedureOrderItem::whereKey($item->id)->exists(), 404);   // S-7
        $data = $request->validate([
            'materials' => ['required', 'array', 'max:30'],
            'materials.*.drug_id' => ['required', 'integer'],
            'materials.*.qty_used' => ['required', 'numeric', 'min:0', 'max:99999'],
            'materials.*.batch_id' => ['nullable', 'integer'],
            'materials.*.pick_reason' => ['nullable', 'string', 'max:200'],
        ]);

        try {
            $result = \Illuminate\Support\Facades\DB::transaction(function () use ($item, $data, $request) {
                $locked = ProcedureOrderItem::whereKey($item->id)->lockForUpdate()->firstOrFail();
                $result = $this->service->recordUsage($locked, $data['materials'], $request->user());
                // The bill tracks actuals — the corrected usage re-reconciles.
                app(\App\Services\ChargeService::class)
                    ->reconcileProcedureConsumables($locked, $request->user());

                return $result;
            });
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        AuditLogger::record('update', $item,
            new: ['materials' => $data['materials']],
            module: 'procedures', pageKey: 'B4.10',
            reason: "Materials recorded on {$item->procedure?->name}");

        $short = empty($result['short']) ? '' : ' Short: '.implode(', ', $result['short']).' (flagged for the stock desk).';

        return back()->with('success', 'Materials recorded.'.$short);
    }

    private function consumableOptions(Request $request): array
    {
        return Drug::forBranch($request->user()->branch_id)
            ->where('is_consumable', true)->where('active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'strength', 'dosage_form_id'])
            ->map(fn ($d) => ['value' => $d->id, 'label' => $d->label()])
            ->all();
    }
}
