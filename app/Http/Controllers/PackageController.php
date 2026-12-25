<?php

namespace App\Http\Controllers;

use App\Models\NumberSequence;
use App\Models\Package;
use App\Models\ServiceItem;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** A9.21 — packages: service bundles charged as ONE invoice line.
 *  `price` set = flat bundle price; NULL = the bundle's worth is the
 *  sum of components' resolved prices. Charge-time expansion (B9.1)
 *  posts the priced header line plus zero-price component rows so the
 *  bill shows what the bundle delivered. */
class PackageController extends Controller
{
    /** D-10 — packages auto-code PKG0001… via the shared MC-* sequence. */
    protected function nextCode(?int $companyId): string
    {
        for ($i = 0; $i < 5; $i++) {
            $candidate = NumberSequence::next($companyId, 'MC-packages',
                ['prefix' => 'PKG', 'pad_length' => 4]);
            if (! Package::withTrashed()->where('company_id', $companyId)
                ->where('code', $candidate)->exists()) {
                return $candidate;
            }
        }
        throw ValidationException::withMessages(['code' => 'Could not allocate a unique package code — enter one manually.']);
    }

    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'billing', pageKey: 'A9.21',
            reason: 'Packages viewed');

        $rows = Package::withTrashed()
            ->with(['items.serviceItem:id,name', 'facilities:id,name'])
            ->orderBy('display_order')->orderBy('id')
            ->get()
            ->map(fn (Package $p) => [
                'id' => $p->id,
                'code' => $p->code,
                'name' => $p->name,
                'price' => $p->price !== null ? (float) $p->price : null,
                'items' => $p->items->map(fn ($i) => [
                    'service_item_id' => $i->service_item_id,
                    'name' => $i->serviceItem?->name,
                    'quantity' => (float) $i->quantity,
                ])->all(),
                'components' => $p->items->count(),
                'facilities' => $p->facilities->pluck('name')->all(),
                'facility_ids' => $p->facilities->pluck('id')->all(),
                'description' => $p->description,
                'active' => (bool) $p->active,
                'deleted' => $p->trashed(),
            ]);

        return Inertia::render('Masters/Packages', [
            'rows' => $rows,
            'serviceOptions' => ServiceItem::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            'facilityOptions' => \App\Models\Branch::query()
                ->where('active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    protected function rules(Request $request): array
    {
        $cid = $request->user()->company_id;
        $company = fn ($table) => Rule::exists($table, 'id')->where('company_id', $cid);

        return [
            'name' => ['required', 'string', 'max:100'],
            'price' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'description' => ['nullable', 'string', 'max:1000'],
            'display_order' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'facility_ids' => ['nullable', 'array'],
            'facility_ids.*' => ['integer', $company('branches')],
            'active' => ['boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.service_item_id' => ['required', 'integer', 'distinct', $company('service_items')],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:99999'],
        ];
    }

    protected function audited(Package $p): array
    {
        return [
            'code' => $p->code, 'name' => $p->name,
            'price' => $p->price !== null ? (float) $p->price : null,
            'items' => $p->items()->with('serviceItem:id,name')->get()
                ->map(fn ($i) => $i->serviceItem?->name.' ×'.(float) $i->quantity)->all(),
            'facilities' => $p->facilities()->pluck('name')->all(),
            'active' => (bool) $p->active,
        ];
    }

    protected function persist(Package $package, array $data): void
    {
        $package->fill([
            'name' => trim($data['name']),
            'price' => $data['price'] ?? null,
            'description' => isset($data['description']) ? trim($data['description']) : null,
            'display_order' => $data['display_order'] ?? 0,
            'active' => (bool) ($data['active'] ?? true),
        ])->save();

        $package->items()->delete();
        $package->items()->createMany(collect($data['items'])->map(fn ($i) => [
            'service_item_id' => $i['service_item_id'],
            'quantity' => $i['quantity'],
        ])->all());
        $package->facilities()->sync($data['facility_ids'] ?? []);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate($this->rules($request));
        $user = $request->user();

        $package = DB::transaction(function () use ($data, $user) {
            $package = new Package;
            $package->code = $this->nextCode($user->company_id);
            $this->persist($package, $data);

            return $package;
        });

        AuditLogger::record('create', $package,
            new: $this->audited($package), module: 'billing', pageKey: 'A9.21');

        return back()->with('success', "Package “{$package->name}” added.");
    }

    public function update(Request $request, Package $package): RedirectResponse
    {
        $data = $request->validate($this->rules($request));

        $old = $this->audited($package);
        DB::transaction(fn () => $this->persist($package, $data));

        AuditLogger::record('update', $package, old: $old,
            new: $this->audited($package), module: 'billing', pageKey: 'A9.21');

        return back()->with('success', "Package “{$package->name}” updated.");
    }

    public function status(Package $package): RedirectResponse
    {
        $package->forceFill(['active' => ! $package->active])->save();

        AuditLogger::record('update', $package,
            old: ['active' => ! $package->active], new: ['active' => $package->active],
            module: 'billing', pageKey: 'A9.21',
            reason: $package->active ? 'Activated' : 'Deactivated');

        return back()->with('success', $package->active ? 'Package activated.' : 'Package deactivated.');
    }

    /** D-7 — a charged package is never deleted, only deactivated;
     *  an uncharged one soft-deletes (records stay). */
    public function destroy(Package $package): RedirectResponse
    {
        if ($package->isInUse()) {
            AuditLogger::record('denied', $package,
                old: $this->audited($package), module: 'billing', pageKey: 'A9.21',
                reason: 'Delete refused — package was charged on an invoice');

            return back()->withErrors(['delete' => "“{$package->name}” has been charged — deactivate it instead."]);
        }

        $package->delete();

        AuditLogger::record('delete', $package,
            old: $this->audited($package), module: 'billing', pageKey: 'A9.21');

        return back()->with('success', "Package “{$package->name}” removed.");
    }
}
