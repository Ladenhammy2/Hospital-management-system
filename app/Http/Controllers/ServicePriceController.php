<?php

namespace App\Http\Controllers;

use App\Models\PatientCategory;
use App\Models\ServiceItem;
use App\Models\ServiceItemPrice;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** A9.4 — effective-dated service tariffs (M-2), same convention as
 *  drug prices: a new row lands `pending` and only a *different* user
 *  approves it (M-6/Z-4) — unless the role holds A9.4S. Approving
 *  supersedes the older approved row in the SAME scope (a category
 *  approval never supersedes the generic fallback). */
class ServicePriceController extends Controller
{
    protected string $module = 'billing';

    public function index(Request $request): Response
    {
        $rows = ServiceItemPrice::with(['serviceItem:id,name,code',
            'patientCategory:id,name', 'createdBy:id,name', 'approvedBy:id,name'])
            ->orderByDesc('id')
            ->limit(500)
            ->get()
            ->map(fn (ServiceItemPrice $p) => [
                'id' => $p->id,
                'service' => $p->serviceItem?->name,
                'service_code' => $p->serviceItem?->code,
                'service_id' => $p->service_item_id,
                'patient_category' => $p->patientCategory?->name,
                'price' => (float) $p->price,
                'effective_from' => $p->effective_from?->toDateString(),
                'status' => $p->status,
                'created_by' => $p->createdBy?->name,
                'created_by_id' => $p->created_by,
                'approved_by' => $p->approvedBy?->name,
                'approved_at' => $p->approved_at?->toDateTimeString(),
            ]);

        return Inertia::render('Billing/ServicePrices', [
            'rows' => $rows,
            'serviceOptions' => ServiceItem::forBranch($request->user()->branch_id)
                ->where('active', true)->orderBy('name')
                ->get(['id', 'name', 'code'])
                ->map(fn (ServiceItem $s) => ['value' => $s->id, 'label' => "{$s->code} — {$s->name}"]),
            'categoryOptions' => PatientCategory::where('active', true)->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (PatientCategory $c) => ['value' => $c->id, 'label' => $c->name]),
            'routes' => [
                'store' => route('billing.service-prices.store'),
                'approve' => route('billing.service-prices.approve', '__ID__'),
                'destroy' => route('billing.service-prices.destroy', '__ID__'),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'service_item_id' => ['required', 'integer',
                Rule::exists('service_items', 'id')->where('company_id', $user->company_id)],
            'patient_category_id' => ['nullable', 'integer',
                Rule::exists('patient_categories', 'id')->where('company_id', $user->company_id)],
            'price' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'effective_from' => ['required', 'date'],
        ]);

        $price = ServiceItemPrice::create($data + ['status' => 'pending']);
        AuditLogger::record('create', $price, new: [
            'service_item_id' => $price->service_item_id,
            'patient_category_id' => $price->patient_category_id,
            'price' => (float) $price->price,
            'effective_from' => $price->effective_from->toDateString(),
        ], module: $this->module, pageKey: 'A9.4',
            reason: 'Service tariff created — pending approval (M-6)');

        return back()->with('success', 'Tariff saved as pending — a second user must approve it before it is chargeable.');
    }

    /** M-6/Z-4: approver MUST differ from the row creator, unless the
     *  role holds the A9.4S self-approval override. */
    public function approve(Request $request, int $id): RedirectResponse
    {
        $price = ServiceItemPrice::findOrFail($id);
        $user = $request->user();

        if (! $price->isPending()) {
            return back()->with('error', 'Only a pending tariff can be approved.');
        }
        if ($price->created_by === $user->id && ! $user->hasPermission('A9.4S', 'approve')) {
            AuditLogger::record('denied', $price, module: $this->module, pageKey: 'A9.4',
                reason: 'Self-approval of a tariff attempt blocked (Z-4)');
            return back()->with('error', 'Separation of duty: you created this tariff — a different user must approve it.');
        }
        $selfApproved = $price->created_by === $user->id;

        DB::transaction(function () use ($price, $user) {
            $price->lockForUpdate();
            ServiceItemPrice::where('service_item_id', $price->service_item_id)
                ->where('status', 'approved')
                ->when($price->patient_category_id,
                    fn ($q) => $q->where('patient_category_id', $price->patient_category_id),
                    fn ($q) => $q->whereNull('patient_category_id'))
                ->where('effective_from', '<=', $price->effective_from)
                ->update(['status' => 'superseded', 'updated_by' => $user->id]);

            $price->forceFill([
                'status' => 'approved',
                'approved_by' => $user->id,
                'approved_at' => now(),
            ])->save();
        });

        AuditLogger::record('approve', $price, new: ['status' => 'approved', 'approved_by' => $user->id],
            module: $this->module, pageKey: 'A9.4',
            reason: 'Service tariff approved'.($selfApproved ? ' (self — A9.4S override)' : ' (Z-4 two-person rule)'));

        return back()->with('success', 'Tariff approved — it now resolves for billing.');
    }

    /** Void a pending row; approved history is never deleted (D-7). */
    public function destroy(Request $request, int $id): RedirectResponse
    {
        $price = ServiceItemPrice::findOrFail($id);

        if (! $price->isPending()) {
            AuditLogger::record('denied', $price, module: $this->module, pageKey: 'A9.4',
                reason: 'Attempt to delete non-pending tariff blocked (D-7)');
            return back()->with('error', 'Only pending rows can be removed — approved history is kept.');
        }

        $old = ['price' => (float) $price->price, 'effective_from' => $price->effective_from->toDateString()];
        $price->delete();
        AuditLogger::record('delete', $price, old: $old, module: $this->module, pageKey: 'A9.4',
            reason: 'Pending service tariff removed');

        return back()->with('success', 'Pending tariff removed.');
    }
}
