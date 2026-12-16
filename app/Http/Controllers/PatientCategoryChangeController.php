<?php

namespace App\Http\Controllers;

use App\Models\Patient;
use App\Models\PatientCategory;
use App\Models\PatientCategoryChange;
use App\Services\AuditLogger;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** B1.9 — category change history + enforcement of the A4.14 flags.
 *  Every change attempt writes an append-only history row: 'applied'
 *  immediately, 'pending' when the target category requires_approval
 *  (resolved by a B1.9.approve holder), 'rejected' on denial.
 *  requires_sponsor blocks until a sponsor is linked (B1.8). */
class PatientCategoryChangeController extends Controller
{
    protected function findPatient(mixed $id): Patient
    {
        return Patient::query()->findOrFail($id);
    }

    /** History row must belong to THIS patient — IDOR guard. */
    protected function findChange(Patient $patient, mixed $changeId): PatientCategoryChange
    {
        return $patient->categoryChanges()->findOrFail($changeId);
    }

    /** History page — list read audited (U-2). */
    public function index($id): Response
    {
        $patient = $this->findPatient($id);

        AuditLogger::record('view', $patient, module: 'patients', pageKey: 'B1.9',
            reason: 'Category history viewed');

        $changes = $patient->categoryChanges()
            ->with(['fromCategory:id,name', 'toCategory:id,name', 'requester:id,name', 'approver:id,name'])
            ->latest()->get()
            ->map(fn (PatientCategoryChange $c) => [
                'id' => $c->id,
                'from' => $c->fromCategory?->name ?? '—',
                'to' => $c->toCategory?->name ?? '—',
                'reason' => $c->reason,
                'status' => $c->status,
                'requested_by' => $c->requester?->name,
                'approved_by' => $c->approver?->name,
                'approved_at' => $c->approved_at?->toIso8601String(),
                'rejection_reason' => $c->rejection_reason,
                'created_at' => $c->created_at?->toIso8601String(),
            ]);

        return Inertia::render('Patients/CategoryHistory', [
            'patient' => [
                'id' => $patient->id,
                'mrn' => $patient->mrn,
                'name' => $patient->fullName(),
                'category' => $patient->category?->name,
                'category_id' => $patient->patient_category_id,
            ],
            'changes' => $changes,
            'categories' => PatientCategory::query()->where('active', true)
                ->forBranch(request()->user()->branch_id)->orderBy('name')
                ->get(['id', 'name', 'requires_sponsor', 'requires_approval']),
        ]);
    }

    public function store(Request $request, $id): RedirectResponse
    {
        $patient = $this->findPatient($id);
        abort_if($patient->merged_into_id, 409, 'Merged records are read-only.');

        $catExists = Rule::exists('patient_categories', 'id');
        if ($cid = TenantContext::companyId()) {
            $catExists->where('company_id', $cid);
        }

        $data = $request->validate([
            'patient_category_id' => ['required', 'integer', $catExists,
                Rule::notIn([$patient->patient_category_id])],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $target = PatientCategory::query()->findOrFail($data['patient_category_id']);

        // Sponsor-gated categories need a coverage link in force (B1.8):
        // inside the validity window on an active sponsor.
        if ($target->requires_sponsor && ! $patient->sponsors()->current()->exists()) {
            return back()->withErrors([
                'patient_category_id' => "“{$target->name}” requires a linked sponsor in force — "
                    .'attach coverage on the Sponsors page first.',
            ]);
        }

        $fromName = $patient->category?->name;

        $change = DB::transaction(function () use ($patient, $target, $data, $request) {
            $status = $target->requires_approval ? 'pending' : 'applied';

            $change = $patient->categoryChanges()->create([
                'from_category_id' => $patient->patient_category_id,
                'to_category_id' => $target->id,
                'reason' => trim($data['reason']),
                'status' => $status,
                'requested_by' => $request->user()->id,
            ]);

            if ($status === 'applied') {
                $patient->update(['patient_category_id' => $target->id]);
            }

            return $change;
        });

        AuditLogger::record('create', $change,
            new: [
                'patient' => $patient->mrn,
                'from' => $fromName,
                'to' => $target->name,
                'status' => $change->status,
            ],
            module: 'patients', pageKey: 'B1.9',
            reason: $change->status === 'pending' ? 'Change requested (awaiting approval)' : 'Category changed');

        if ($change->status === 'applied') {
            AuditLogger::record('update', $patient,
                old: ['category' => $fromName],
                new: ['category' => $target->name],
                module: 'patients', pageKey: 'B1.9');
        }

        return back()->with('success', $change->status === 'pending'
            ? "Change to “{$target->name}” submitted for approval."
            : "Category changed to “{$target->name}”.");
    }

    /** Approve a pending change — applies it to the patient. */
    public function approve(Request $request, $id, $change): RedirectResponse
    {
        $patient = $this->findPatient($id);
        abort_if($patient->merged_into_id, 409, 'Merged records are read-only.');
        $change = $this->findChange($patient, $change);

        abort_unless($change->status === 'pending', 409, 'Only pending changes can be approved.');

        DB::transaction(function () use ($patient, $change, $request) {
            $change->update([
                'status' => 'applied',
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
            ]);
            $patient->update(['patient_category_id' => $change->to_category_id]);
        });

        AuditLogger::record('update', $change,
            old: ['status' => 'pending'], new: ['status' => 'applied', 'patient' => $patient->mrn],
            module: 'patients', pageKey: 'B1.9', reason: 'Change approved');
        AuditLogger::record('update', $patient,
            old: ['category' => $change->fromCategory?->name],
            new: ['category' => $change->toCategory?->name],
            module: 'patients', pageKey: 'B1.9', reason: 'Approved category change');

        return back()->with('success', "Category changed to “{$change->toCategory?->name}”.");
    }

    /** Reject a pending change — patient keeps the current category. */
    public function reject(Request $request, $id, $change): RedirectResponse
    {
        $patient = $this->findPatient($id);
        $change = $this->findChange($patient, $change);

        abort_unless($change->status === 'pending', 409, 'Only pending changes can be rejected.');

        $data = $request->validate(['rejection_reason' => ['nullable', 'string', 'max:500']]);

        $change->update([
            'status' => 'rejected',
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
            'rejection_reason' => isset($data['rejection_reason']) ? trim($data['rejection_reason']) : null,
        ]);

        AuditLogger::record('update', $change,
            old: ['status' => 'pending'],
            new: ['status' => 'rejected', 'patient' => $patient->mrn],
            module: 'patients', pageKey: 'B1.9',
            reason: $data['rejection_reason'] ?? 'Change rejected');

        return back()->with('success', 'Category change rejected.');
    }
}
