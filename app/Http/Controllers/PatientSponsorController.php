<?php

namespace App\Http\Controllers;

use App\Models\Patient;
use App\Models\PatientSponsor;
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

/** B1.8 — patient ↔ sponsor coverage links. A "current" link (inside
 *  its validity window on an active sponsor) is what satisfies a
 *  category's requires_sponsor flag in B1.9. Records resolve through
 *  the tenant scopes inside the method (S-5). */
class PatientSponsorController extends Controller
{
    protected function findPatient(mixed $id): Patient
    {
        return Patient::query()->findOrFail($id);
    }

    /** Link must belong to THIS patient — IDOR guard. */
    protected function findLink(Patient $patient, mixed $linkId): PatientSponsor
    {
        return $patient->sponsors()->findOrFail($linkId);
    }

    /** Sponsors page — list read audited (U-2). */
    public function index($id): Response
    {
        $patient = $this->findPatient($id);

        AuditLogger::record('view', $patient, module: 'patients', pageKey: 'B1.8',
            reason: 'Sponsors viewed');

        $links = $patient->sponsors()->with(['sponsor:id,name,sponsor_type,active', 'plan:id,sponsor_id,name', 'creator:id,name'])
            ->orderByDesc('is_primary')->latest()->get()
            ->map(fn (PatientSponsor $s) => [
                'id' => $s->id,
                'sponsor_id' => $s->sponsor_id,
                'sponsor_name' => $s->sponsor?->name,
                'sponsor_type' => $s->sponsor?->sponsor_type,
                'sponsor_active' => (bool) $s->sponsor?->active,
                'member_no' => $s->member_no,
                'policy_no' => $s->policy_no,
                // A9.18 — the enrolled plan product (under the sponsor).
                'insurance_plan_id' => $s->insurance_plan_id,
                'plan_name' => $s->plan?->name,
                'valid_from' => $s->valid_from?->toDateString(),
                'valid_to' => $s->valid_to?->toDateString(),
                'coverage_limit' => $s->coverage_limit,
                'coverage_effective' => $s->coverageLimit(),
                // A9.20 — member override over the plan/sponsor default.
                'copay_pct' => $s->copay_pct !== null ? (float) $s->copay_pct : null,
                'copay_effective' => $s->copayPct(),
                'covers_categories' => $s->covers_categories,
                'is_primary' => $s->is_primary,
                'is_current' => $s->isCurrent(),
                'notes' => $s->notes,
                'created_by' => $s->creator?->name,
                'created_at' => $s->created_at?->toIso8601String(),
            ]);

        return Inertia::render('Patients/Sponsors', [
            'patient' => [
                'id' => $patient->id,
                'mrn' => $patient->mrn,
                'name' => $patient->fullName(),
            ],
            'links' => $links,
            'sponsors' => Sponsor::query()->where('active', true)
                ->forBranch(request()->user()->branch_id)->orderBy('name')
                ->get(['id', 'name', 'sponsor_type', 'copay_pct']),
            // A9.20 — the coverage whitelist picks service categories.
            'categoryOptions' => \App\Models\ServiceCategory::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            // A9.18 — plan picker, filtered client-side by sponsor.
            'planOptions' => \App\Models\InsurancePlan::query()->where('active', true)
                ->orderBy('name')->get(['id', 'sponsor_id', 'name', 'copay_pct', 'coverage_limit']),
        ]);
    }

    protected function rules(): array
    {
        $sponsorExists = Rule::exists('sponsors', 'id');
        $planExists = Rule::exists('insurance_plans', 'id');
        if ($cid = TenantContext::companyId()) {
            $sponsorExists->where('company_id', $cid);
            $planExists->where('company_id', $cid);
        }

        return [
            'sponsor_id' => ['required', 'integer', $sponsorExists],
            'insurance_plan_id' => ['nullable', 'integer', $planExists],
            'member_no' => ['nullable', 'string', 'max:60'],
            'policy_no' => ['nullable', 'string', 'max:60'],
            'valid_from' => ['nullable', 'date'],
            'valid_to' => ['nullable', 'date', 'after_or_equal:valid_from'],
            'coverage_limit' => ['nullable', 'numeric', 'min:0'],
            'copay_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'covers_categories' => ['nullable', 'array'],
            'covers_categories.*' => ['integer', Rule::exists('service_categories', 'id')
                ->where(fn ($q) => TenantContext::companyId()
                    ? $q->where('company_id', TenantContext::companyId()) : $q)],
            'is_primary' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    protected function checkEditable(Patient $patient): void
    {
        abort_if($patient->merged_into_id, 409, 'Merged records are read-only.');
    }

    /** The plan must belong to the chosen sponsor — a member can't be
     *  enrolled on another insurer's product. */
    protected function assertPlanMatchesSponsor(array $data, Sponsor $sponsor): void
    {
        if (empty($data['insurance_plan_id'])) {
            return;
        }
        $plan = \App\Models\InsurancePlan::query()->findOrFail($data['insurance_plan_id']);
        if ($plan->sponsor_id !== $sponsor->id) {
            throw ValidationException::withMessages([
                'insurance_plan_id' => "“{$plan->name}” is not a {$sponsor->name} plan.",
            ]);
        }
        if (! $plan->active) {
            throw ValidationException::withMessages([
                'insurance_plan_id' => "“{$plan->name}” is deactivated.",
            ]);
        }
    }

    protected function fill(PatientSponsor $link, array $data): void
    {
        $link->fill([
            'insurance_plan_id' => $data['insurance_plan_id'] ?? null,
            'member_no' => isset($data['member_no']) ? trim($data['member_no']) : null,
            'policy_no' => isset($data['policy_no']) ? trim($data['policy_no']) : null,
            'valid_from' => $data['valid_from'] ?? null,
            'valid_to' => $data['valid_to'] ?? null,
            'coverage_limit' => $data['coverage_limit'] ?? null,
            'copay_pct' => $data['copay_pct'] ?? null,
            // An empty whitelist means "no restriction" — store NULL.
            'covers_categories' => ! empty($data['covers_categories'])
                ? array_map('intval', $data['covers_categories']) : null,
            'is_primary' => (bool) ($data['is_primary'] ?? false),
            'notes' => isset($data['notes']) ? trim($data['notes']) : null,
        ]);
    }

    public function store(Request $request, $id): RedirectResponse
    {
        $patient = $this->findPatient($id);
        $this->checkEditable($patient);
        $data = $request->validate($this->rules());

        $sponsor = Sponsor::query()->findOrFail($data['sponsor_id']);
        if (! $sponsor->active) {
            throw ValidationException::withMessages([
                'sponsor_id' => "“{$sponsor->name}” is deactivated.",
            ]);
        }

        $this->assertPlanMatchesSponsor($data, $sponsor);

        $link = DB::transaction(function () use ($patient, $sponsor, $data) {
            $link = $patient->sponsors()->make(['sponsor_id' => $sponsor->id]);
            $this->fill($link, $data);
            $link->save();

            if ($link->is_primary) {
                $patient->sponsors()->whereKeyNot($link->id)->update(['is_primary' => false]);
            }

            return $link;
        });

        AuditLogger::record('create', $link,
            new: [
                'patient' => $patient->mrn, 'sponsor' => $sponsor->name,
                'member_no' => $link->member_no, 'is_primary' => $link->is_primary,
            ],
            module: 'patients', pageKey: 'B1.8');

        return back()->with('success', "Linked to “{$sponsor->name}”.");
    }

    public function update(Request $request, $id, $link): RedirectResponse
    {
        $patient = $this->findPatient($id);
        $this->checkEditable($patient);
        $link = $this->findLink($patient, $link);

        $data = $request->validate($this->rules());
        $sponsor = Sponsor::query()->findOrFail($data['sponsor_id']);
        if (! $sponsor->active) {
            throw ValidationException::withMessages([
                'sponsor_id' => "“{$sponsor->name}” is deactivated.",
            ]);
        }
        $this->assertPlanMatchesSponsor($data, $sponsor);

        $old = $link->only(['sponsor_id', 'member_no', 'policy_no', 'is_primary'])
            + ['sponsor' => $link->sponsor?->name];

        DB::transaction(function () use ($patient, $link, $sponsor, $data) {
            $link->sponsor_id = $sponsor->id;
            $this->fill($link, $data);
            $link->save();

            if ($link->is_primary) {
                $patient->sponsors()->whereKeyNot($link->id)->update(['is_primary' => false]);
            }
        });

        AuditLogger::record('update', $link,
            old: $old,
            new: $link->only(['sponsor_id', 'member_no', 'policy_no', 'is_primary'])
                + ['sponsor' => $sponsor->name, 'patient' => $patient->mrn],
            module: 'patients', pageKey: 'B1.8');

        return back()->with('success', "Link to “{$sponsor->name}” updated.");
    }

    /** One-click primary promotion — exactly one primary payer per patient. */
    public function setPrimary($id, $link): RedirectResponse
    {
        $patient = $this->findPatient($id);
        $this->checkEditable($patient);
        $link = $this->findLink($patient, $link);

        if (! $link->is_primary) {
            DB::transaction(function () use ($patient, $link) {
                $link->update(['is_primary' => true]);
                $patient->sponsors()->whereKeyNot($link->id)->update(['is_primary' => false]);
            });

            AuditLogger::record('update', $link,
                old: ['is_primary' => false], new: ['is_primary' => true, 'patient' => $patient->mrn],
                module: 'patients', pageKey: 'B1.8', reason: 'Promoted to primary payer');
        }

        return back()->with('success', "“{$link->sponsor?->name}” is now the primary payer.");
    }

    /** Soft delete — the coverage record is retained for audit (D-7). */
    public function destroy($id, $link): RedirectResponse
    {
        $patient = $this->findPatient($id);
        $this->checkEditable($patient);
        $link = $this->findLink($patient, $link);

        $link->delete();

        AuditLogger::record('delete', $link,
            old: ['sponsor' => $link->sponsor?->name, 'member_no' => $link->member_no, 'patient' => $patient->mrn],
            module: 'patients', pageKey: 'B1.8');

        return back()->with('success', "Link to “{$link->sponsor?->name}” removed.");
    }
}
