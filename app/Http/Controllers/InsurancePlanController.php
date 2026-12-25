<?php

namespace App\Http\Controllers;

use App\Models\InsurancePlan;
use App\Models\NumberSequence;
use App\Models\ServiceCategory;
use App\Models\Sponsor;
use App\Services\AuditLogger;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** A9.18 — insurance plans: the product layer under a sponsor
 *  (insurer). Patient coverage links (B1.8) pick a plan; plan
 *  defaults cascade where the member row is silent — copay →
 *  coverage limit → category whitelist. Rows are keyed
 *  (sponsor_id, name) — plan names repeat across sponsors. */
class InsurancePlanController extends Controller
{
    /** D-10 — plans auto-code PLN0001… via the shared MC-* sequence
     *  (reconfigurable under A1.9). */
    protected function nextCode(?int $companyId): string
    {
        for ($i = 0; $i < 5; $i++) {
            $candidate = NumberSequence::next($companyId, 'MC-insurance_plans',
                ['prefix' => 'PLN', 'pad_length' => 4]);
            if (! InsurancePlan::withTrashed()->where('company_id', $companyId)
                ->where('code', $candidate)->exists()) {
                return $candidate;
            }
        }
        throw ValidationException::withMessages(['code' => 'Could not allocate a unique plan code — enter one manually.']);
    }

    public function index(Request $request): Response
    {
        $user = $request->user();

        AuditLogger::record('view', null, module: 'billing', pageKey: 'A9.18',
            reason: 'Insurance plans viewed');

        $rows = InsurancePlan::withTrashed()
            ->with(['sponsor:id,name,sponsor_type,active', 'facilities:id,name'])
            ->orderBy('display_order')->orderBy('id')
            ->get()
            ->map(fn (InsurancePlan $p) => [
                'id' => $p->id,
                'code' => $p->code,
                'name' => $p->name,
                'sponsor' => $p->sponsor?->name,
                'sponsor_id' => $p->sponsor_id,
                'sponsor_active' => (bool) $p->sponsor?->active,
                'copay_pct' => $p->copay_pct !== null ? (float) $p->copay_pct : null,
                'coverage_limit' => $p->coverage_limit !== null ? (float) $p->coverage_limit : null,
                'covers_categories' => $p->covers_categories,
                'covers_label' => $p->covers_categories === null ? 'All categories'
                    : count($p->covers_categories).' categories',
                'members' => \App\Models\PatientSponsor::where('insurance_plan_id', $p->id)->count(),
                'facilities' => $p->facilities->pluck('name')->all(),
                'facility_ids' => $p->facilities->pluck('id')->all(),
                'description' => $p->description,
                'active' => (bool) $p->active,
                'deleted' => $p->trashed(),
            ]);

        return Inertia::render('Masters/InsurancePlans', [
            'rows' => $rows,
            'sponsorOptions' => Sponsor::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name', 'sponsor_type']),
            'categoryOptions' => ServiceCategory::query()->where('active', true)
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
            'sponsor_id' => ['required', 'integer', $company('sponsors')],
            'name' => ['required', 'string', 'max:100'],
            'copay_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'coverage_limit' => ['nullable', 'numeric', 'min:0'],
            'covers_categories' => ['nullable', 'array'],
            'covers_categories.*' => ['integer', $company('service_categories')],
            'description' => ['nullable', 'string', 'max:1000'],
            'display_order' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'facility_ids' => ['nullable', 'array'],
            'facility_ids.*' => ['integer', $company('branches')],
            'active' => ['boolean'],
        ];
    }

    /** (sponsor_id, name) is the row's identity — plan names repeat
     *  across sponsors but not within one sponsor's catalogue. */
    protected function rejectDuplicate(array $data, ?int $ignoreId = null): void
    {
        $dupe = InsurancePlan::query()
            ->where('sponsor_id', $data['sponsor_id'])
            ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($data['name']))])
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
            ->exists();

        if ($dupe) {
            throw ValidationException::withMessages([
                'name' => 'This sponsor already has a plan with that name.',
            ]);
        }
    }

    protected function fill(InsurancePlan $plan, array $data): void
    {
        $plan->fill([
            'sponsor_id' => $data['sponsor_id'],
            'name' => trim($data['name']),
            'copay_pct' => $data['copay_pct'] ?? null,
            'coverage_limit' => $data['coverage_limit'] ?? null,
            'covers_categories' => ! empty($data['covers_categories'])
                ? array_map('intval', $data['covers_categories']) : null,
            'description' => isset($data['description']) ? trim($data['description']) : null,
            'display_order' => $data['display_order'] ?? 0,
            'active' => (bool) ($data['active'] ?? true),
        ]);
    }

    protected function audited(InsurancePlan $p): array
    {
        return [
            'code' => $p->code, 'name' => $p->name,
            'sponsor' => $p->sponsor()->first()?->name,
            'copay_pct' => $p->copay_pct !== null ? (float) $p->copay_pct : null,
            'coverage_limit' => $p->coverage_limit !== null ? (float) $p->coverage_limit : null,
            'covers_categories' => $p->covers_categories,
            'facilities' => $p->facilities()->pluck('name')->all(),
            'active' => (bool) $p->active,
        ];
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate($this->rules($request));
        $this->rejectDuplicate($data);
        $user = $request->user();

        $plan = DB::transaction(function () use ($data, $user) {
            $plan = new InsurancePlan;
            $plan->code = $this->nextCode($user->company_id);
            $this->fill($plan, $data);
            $plan->save();
            $plan->facilities()->sync($data['facility_ids'] ?? []);

            return $plan;
        });

        AuditLogger::record('create', $plan,
            new: $this->audited($plan), module: 'billing', pageKey: 'A9.18');

        return back()->with('success', "Plan “{$plan->name}” added.");
    }

    public function update(Request $request, InsurancePlan $insurancePlan): RedirectResponse
    {
        $data = $request->validate($this->rules($request));
        $this->rejectDuplicate($data, $insurancePlan->id);

        $old = $this->audited($insurancePlan);

        DB::transaction(function () use ($insurancePlan, $data) {
            $this->fill($insurancePlan, $data);
            $insurancePlan->save();
            $insurancePlan->facilities()->sync($data['facility_ids'] ?? []);
        });

        AuditLogger::record('update', $insurancePlan, old: $old,
            new: $this->audited($insurancePlan), module: 'billing', pageKey: 'A9.18');

        return back()->with('success', "Plan “{$insurancePlan->name}” updated.");
    }

    public function status(InsurancePlan $insurancePlan): RedirectResponse
    {
        $insurancePlan->forceFill(['active' => ! $insurancePlan->active])->save();

        AuditLogger::record('update', $insurancePlan,
            old: ['active' => ! $insurancePlan->active], new: ['active' => $insurancePlan->active],
            module: 'billing', pageKey: 'A9.18',
            reason: $insurancePlan->active ? 'Activated' : 'Deactivated');

        return back()->with('success', $insurancePlan->active ? 'Plan activated.' : 'Plan deactivated.');
    }

    /** D-7 — a plan linked to members is never deleted, only
     *  deactivated; an unlinked plan soft-deletes (records stay). */
    public function destroy(InsurancePlan $insurancePlan): RedirectResponse
    {
        if ($insurancePlan->isInUse()) {
            AuditLogger::record('denied', $insurancePlan,
                old: $this->audited($insurancePlan), module: 'billing', pageKey: 'A9.18',
                reason: 'Delete refused — plan is linked to member coverage');

            return back()->withErrors(['delete' => "“{$insurancePlan->name}” is linked to member coverage — deactivate it instead."]);
        }

        $insurancePlan->delete();

        AuditLogger::record('delete', $insurancePlan,
            old: $this->audited($insurancePlan), module: 'billing', pageKey: 'A9.18');

        return back()->with('success', "Plan “{$insurancePlan->name}” removed.");
    }
}
