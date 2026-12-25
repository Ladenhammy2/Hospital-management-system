<?php

namespace App\Http\Controllers;

use App\Models\StockBin;
use App\Models\Store;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** A8.21 — stock bins: named shelf/put-away locations under a store.
 *  Batches carry `bin_id`; a bin holding batches refuses delete. */
class StockBinController extends Controller
{
    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'pharmacy', pageKey: 'A8.21',
            reason: 'Stock bins viewed');

        $rows = StockBin::withTrashed()
            ->with('store:id,name')
            ->withCount('batches')
            ->orderBy('store_id')->orderBy('code')
            ->get()
            ->map(fn (StockBin $b) => [
                'id' => $b->id,
                'store' => $b->store?->name,
                'store_id' => $b->store_id,
                'code' => $b->code,
                'name' => $b->name,
                'description' => $b->description,
                'batches' => $b->batches_count,
                'active' => (bool) $b->active,
                'deleted' => $b->trashed(),
            ]);

        return Inertia::render('Masters/StockBins', [
            'rows' => $rows,
            'storeOptions' => Store::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
        ]);
    }

    protected function rules(Request $request, ?StockBin $bin = null): array
    {
        $cid = $request->user()->company_id;

        return [
            'store_id' => ['required', 'integer',
                Rule::exists('stores', 'id')->where('company_id', $cid)],
            'code' => ['required', 'string', 'max:30',
                Rule::unique('stock_bins', 'code')
                    ->where('store_id', $request->input('store_id'))
                    ->ignore($bin?->id)],
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:300'],
        ];
    }

    protected function audited(StockBin $b): array
    {
        return [
            'store' => $b->store?->name, 'code' => $b->code, 'name' => $b->name,
            'active' => (bool) $b->active,
        ];
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate($this->rules($request));

        $bin = StockBin::create([
            'store_id' => $data['store_id'],
            'code' => strtoupper(trim($data['code'])),
            'name' => trim($data['name']),
            'description' => isset($data['description']) ? trim($data['description']) : null,
        ]);

        AuditLogger::record('create', $bin, new: $this->audited($bin),
            module: 'pharmacy', pageKey: 'A8.21');

        return back()->with('success', "Bin “{$bin->name}” added.");
    }

    public function update(Request $request, StockBin $stockBin): RedirectResponse
    {
        $data = $request->validate($this->rules($request, $stockBin));

        $old = $this->audited($stockBin);
        $stockBin->forceFill([
            'store_id' => $data['store_id'],
            'code' => strtoupper(trim($data['code'])),
            'name' => trim($data['name']),
            'description' => isset($data['description']) ? trim($data['description']) : null,
        ])->save();

        AuditLogger::record('update', $stockBin, old: $old, new: $this->audited($stockBin),
            module: 'pharmacy', pageKey: 'A8.21');

        return back()->with('success', "Bin “{$stockBin->name}” updated.");
    }

    public function status(StockBin $stockBin): RedirectResponse
    {
        $stockBin->forceFill(['active' => ! $stockBin->active])->save();

        AuditLogger::record('update', $stockBin,
            old: ['active' => ! $stockBin->active], new: ['active' => $stockBin->active],
            module: 'pharmacy', pageKey: 'A8.21',
            reason: $stockBin->active ? 'Activated' : 'Deactivated');

        return back()->with('success', $stockBin->active ? 'Bin activated.' : 'Bin deactivated.');
    }

    /** D-7 — a bin holding batches is never deleted, only deactivated. */
    public function destroy(StockBin $stockBin): RedirectResponse
    {
        if ($stockBin->isInUse()) {
            AuditLogger::record('denied', $stockBin, old: $this->audited($stockBin),
                module: 'pharmacy', pageKey: 'A8.21',
                reason: 'Delete refused — batches point at this bin');

            return back()->withErrors(['delete' => "“{$stockBin->name}” has batches assigned — deactivate it instead."]);
        }

        $old = $this->audited($stockBin);
        $stockBin->delete();

        AuditLogger::record('delete', $stockBin, old: $old,
            module: 'pharmacy', pageKey: 'A8.21');

        return back()->with('success', "Bin “{$stockBin->name}” removed.");
    }
}
