<?php

namespace App\Services;

use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Staff;
use App\Models\User;
use App\Scopes\BranchScope;
use App\Support\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * B13.2 — Leave management rules (K-4: every caller goes through here).
 *
 * - days_count is derived server-side as inclusive calendar days —
 *   never trusted from the client (V-9).
 * - A staff member may not hold two overlapping pending/approved
 *   requests of any type.
 * - Entitlement is enforced when the leave type is capped
 *   (annual_entitlement_days not null): entitlement + carry-forward +
 *   manual adjustment − approved − pending ≥ requested days (F-10).
 * - Type rules honoured: gender applicability, max consecutive days,
 *   mandatory document, approval requirement. Types that don't need
 *   approval auto-approve on submit.
 * - Z-4: the requester's linked user can neither approve nor reject
 *   the request (use cancel). Approving re-checks entitlement +
 *   overlap — both may have changed since submission.
 */
class LeaveService
{
    public const BLOCKED_STAFF_STATUSES = ['exited', 'suspended'];

    /** @param array{staff_id:int, leave_type_id:int, starts_at:string, ends_at:string, reason:string} $data */
    public function submit(array $data, ?UploadedFile $document, User $actor): LeaveRequest
    {
        $staff = Staff::query()->find($data['staff_id']);
        if (! $staff) {
            throw ValidationException::withMessages(['staff_id' => 'Unknown staff member (S-7).']);
        }
        if (! $staff->active || in_array($staff->employment_status, self::BLOCKED_STAFF_STATUSES, true)) {
            throw ValidationException::withMessages(['staff_id' => "{$staff->name} is {$staff->employment_status} — cannot request leave."]);
        }

        $type = LeaveType::query()->forBranch(TenantContext::branchId())->where('active', true)
            ->find($data['leave_type_id']);
        if (! $type) {
            throw ValidationException::withMessages(['leave_type_id' => 'Unknown or inactive leave type for this facility.']);
        }
        if ($type->gender_id && $type->gender_id !== $staff->gender_id) {
            throw ValidationException::withMessages(['leave_type_id' => "{$type->name} is not applicable to this staff member."]);
        }

        $startsAt = Carbon::parse($data['starts_at'])->toDateString();
        $endsAt = Carbon::parse($data['ends_at'])->toDateString();
        if ($endsAt < $startsAt) {
            throw ValidationException::withMessages(['ends_at' => 'The end date must be on or after the start date.']);
        }

        $days = round(Carbon::parse($startsAt)->diffInDays(Carbon::parse($endsAt)) + 1, 1); // inclusive
        if ($type->max_consecutive_days && $days > $type->max_consecutive_days) {
            throw ValidationException::withMessages([
                'ends_at' => "{$type->name} allows at most {$type->max_consecutive_days} consecutive days (requested {$days}).",
            ]);
        }

        if ($type->requires_document && ! $document) {
            throw ValidationException::withMessages(['document' => "{$type->name} requires a supporting document."]);
        }

        return DB::transaction(function () use ($staff, $type, $startsAt, $endsAt, $days, $data, $document, $actor) {
            $this->assertNoOverlap($staff, $startsAt, $endsAt);

            $year = (int) Carbon::parse($startsAt)->format('Y');
            if ($type->annual_entitlement_days !== null) {
                $balance = $this->balance($staff, $type, $year);
                if ($days > $balance['remaining']) {
                    throw ValidationException::withMessages([
                        'ends_at' => "{$type->name} balance is {$balance['remaining']} day(s) — {$days} requested.",
                    ]);
                }
            }

            $autoApprove = ! $type->requires_approval;
            $request = new LeaveRequest([
                'staff_id' => $staff->id,
                'leave_type_id' => $type->id,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'days_count' => $days,
                'reason' => trim((string) $data['reason']),
                'status' => $autoApprove ? 'approved' : 'pending',
            ]);
            if ($autoApprove) {
                $request->approved_by = $actor->id;
                $request->approved_at = now();
            }
            $request->save();

            if ($document) {
                $request->forceFill([
                    'attachment_path' => DocumentUploadService::store($document, "leave/{$request->id}"),
                    'attachment_name' => $document->getClientOriginalName(),
                ])->save();
            }

            AuditLogger::record('create', $request, new: [
                'staff' => $staff->name, 'type' => $type->name,
                'window' => "{$startsAt} → {$endsAt}", 'days' => $days, 'status' => $request->status,
            ], module: 'hr', pageKey: 'B13.2', reason: "Leave requested ({$days} day(s))", user: $actor);

            return $request->fresh(['leaveType', 'staff']);
        });
    }

    public function approve(LeaveRequest $request, User $actor): LeaveRequest
    {
        return DB::transaction(function () use ($request, $actor) {
            $request = LeaveRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            if (! $request->isPending()) {
                throw ValidationException::withMessages(['request' => 'Only a pending request can be approved.']);
            }
            $this->assertNotOwnRequest($request, $actor, 'approve');

            // Re-verify — balance and overlap may have shifted since submission.
            $this->assertNoOverlap($request->staff, $request->starts_at->toDateString(), $request->ends_at->toDateString(), $request->id);
            $type = $request->leaveType;
            if ($type->annual_entitlement_days !== null) {
                $year = (int) $request->starts_at->format('Y');
                $balance = $this->balance($request->staff, $type, $year, $request->id);
                if ((float) $request->days_count > $balance['remaining']) {
                    throw ValidationException::withMessages([
                        'request' => "{$type->name} balance is now {$balance['remaining']} day(s) — {$request->days_count} requested. Adjust or reject.",
                    ]);
                }
            }

            $request->forceFill([
                'status' => 'approved', 'approved_by' => $actor->id, 'approved_at' => now(),
            ])->save();

            AuditLogger::record('update', $request, old: ['status' => 'pending'], new: ['status' => 'approved'],
                module: 'hr', pageKey: 'B13.2', reason: 'Leave approved', user: $actor);

            return $request->fresh();
        });
    }

    public function reject(LeaveRequest $request, string $reason, User $actor): LeaveRequest
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['rejection_reason' => 'A reason is required to reject leave.']);
        }

        return DB::transaction(function () use ($request, $reason, $actor) {
            $request = LeaveRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            if (! $request->isPending()) {
                throw ValidationException::withMessages(['request' => 'Only a pending request can be rejected.']);
            }
            $this->assertNotOwnRequest($request, $actor, 'reject');

            $request->forceFill([
                'status' => 'rejected', 'rejected_by' => $actor->id,
                'rejected_at' => now(), 'rejection_reason' => trim($reason),
            ])->save();

            AuditLogger::record('update', $request, old: ['status' => 'pending'],
                new: ['status' => 'rejected', 'reason' => trim($reason)],
                module: 'hr', pageKey: 'B13.2', reason: "Leave rejected: {$reason}", user: $actor);

            return $request->fresh();
        });
    }

    /** Cancel a pending or approved request — frees the days (balances derive). */
    public function cancel(LeaveRequest $request, string $reason, User $actor): LeaveRequest
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['cancel_reason' => 'A reason is required to cancel leave.']);
        }

        return DB::transaction(function () use ($request, $reason, $actor) {
            $request = LeaveRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            if (! in_array($request->status, LeaveRequest::COUNTING, true)) {
                throw ValidationException::withMessages(['request' => 'Only a pending or approved request can be cancelled.']);
            }
            if ($request->approved_by && $request->approved_by === $actor->id && $request->staff?->user_id !== $actor->id) {
                // approver may cancel their own approval — allowed.
            }

            $old = $request->status;
            $request->forceFill([
                'status' => 'cancelled', 'cancelled_by' => $actor->id,
                'cancelled_at' => now(), 'cancel_reason' => trim($reason),
            ])->save();

            AuditLogger::record('update', $request, old: ['status' => $old],
                new: ['status' => 'cancelled', 'reason' => trim($reason)],
                module: 'hr', pageKey: 'B13.2', reason: "Leave cancelled: {$reason}", user: $actor);

            return $request->fresh();
        });
    }

    /**
     * HR adjustment of a yearly entitlement — upserts the balance row.
     * Reason is mandatory and audited (U-2); the adjustment may be negative.
     */
    public function adjustBalance(Staff $staff, LeaveType $type, int $year, ?float $entitled, ?float $carried, float $adjustment, string $reason, User $actor): LeaveBalance
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['notes' => 'A reason is required for a balance adjustment.']);
        }
        if ($year < 2000 || $year > 2100) {
            throw ValidationException::withMessages(['year' => 'Invalid balance year.']);
        }

        return DB::transaction(function () use ($staff, $type, $year, $entitled, $carried, $adjustment, $reason, $actor) {
            $balance = LeaveBalance::firstOrNew([
                'staff_id' => $staff->id, 'leave_type_id' => $type->id, 'year' => $year,
            ]);
            $old = $balance->exists ? [
                'entitled' => (float) $balance->entitled_days,
                'carried' => (float) $balance->carried_forward_days,
                'adjustment' => (float) $balance->manual_adjustment_days,
            ] : null;

            $balance->fill([
                'entitled_days' => $entitled ?? $balance->entitled_days ?? $type->annual_entitlement_days ?? 0,
                'carried_forward_days' => $carried ?? $balance->carried_forward_days ?? 0,
                'manual_adjustment_days' => $adjustment,
                'notes' => trim($reason),
            ]);
            $balance->save();

            AuditLogger::record($old ? 'update' : 'create', $balance, old: $old ?? [], new: [
                'staff' => $staff->name, 'type' => $type->name, 'year' => $year,
                'entitled' => (float) $balance->entitled_days,
                'carried' => (float) $balance->carried_forward_days,
                'adjustment' => (float) $balance->manual_adjustment_days,
            ], module: 'hr', pageKey: 'B13.2', reason: "Leave balance adjusted: {$reason}", user: $actor);

            return $balance;
        });
    }

    /**
     * Derived balance for one staff × type × year (F-10). Entitlement
     * falls back to the type's annual entitlement when no row exists.
     *
     * @return array{entitled:float,carried:float,adjustment:float,taken:float,pending:float,remaining:float}
     */
    public function balance(Staff $staff, LeaveType $type, int $year, ?int $exceptRequestId = null): array
    {
        $row = LeaveBalance::where('staff_id', $staff->id)
            ->where('leave_type_id', $type->id)->where('year', $year)->first();

        $entitled = $row ? (float) $row->entitled_days : (float) ($type->annual_entitlement_days ?? 0);
        $carried = $row ? (float) $row->carried_forward_days : 0.0;
        $adjustment = $row ? (float) $row->manual_adjustment_days : 0.0;

        $requests = LeaveRequest::withoutGlobalScope(BranchScope::class)
            ->where('staff_id', $staff->id)->where('leave_type_id', $type->id)
            ->counting()->whereYear('starts_at', $year)
            ->when($exceptRequestId, fn ($q) => $q->where('id', '!=', $exceptRequestId))
            ->get(['status', 'days_count']);

        $taken = round((float) $requests->where('status', 'approved')->sum('days_count'), 1);
        $pending = round((float) $requests->where('status', 'pending')->sum('days_count'), 1);
        $total = round($entitled + $carried + $adjustment, 1);

        return [
            'entitled' => $entitled, 'carried' => $carried, 'adjustment' => $adjustment,
            'taken' => $taken, 'pending' => $pending,
            'remaining' => round($total - $taken - $pending, 1),
        ];
    }

    /** Full balance sheet: one row per active leave type for the year. */
    public function balanceSheet(Staff $staff, int $year): array
    {
        return LeaveType::query()->forBranch(TenantContext::branchId())->where('active', true)
            ->orderBy('name')->get()
            ->map(fn (LeaveType $t) => [
                'leave_type_id' => $t->id,
                'type' => $t->name,
                'code' => $t->code,
                'is_paid' => (bool) $t->is_paid,
                'capped' => $t->annual_entitlement_days !== null,
            ] + $this->balance($staff, $t, $year))
            ->all();
    }

    /** Stream the supporting document through the authorised route (S-17). */
    public function documentStream(LeaveRequest $request)
    {
        if (! $request->attachment_path || ! Storage::disk('private')->exists($request->attachment_path)) {
            abort(404);
        }

        return Storage::disk('private')->response(
            $request->attachment_path,
            $request->attachment_name ?? 'leave-document',
        );
    }

    /** Refuse when another pending/approved request overlaps the window. */
    protected function assertNoOverlap(Staff $staff, string $from, string $to, ?int $exceptId = null): void
    {
        $clash = LeaveRequest::withoutGlobalScope(BranchScope::class)
            ->where('staff_id', $staff->id)->counting()->overlapping($from, $to)
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->first();
        if ($clash) {
            throw ValidationException::withMessages([
                'starts_at' => "{$staff->name} already has {$clash->status} leave {$clash->starts_at->toDateString()} → {$clash->ends_at->toDateString()}.",
            ]);
        }
    }

    /** Z-4 — the requester's linked user must not approve or reject it. */
    protected function assertNotOwnRequest(LeaveRequest $request, User $actor, string $verb): void
    {
        if ($request->staff?->user_id === $actor->id) {
            throw ValidationException::withMessages([
                'request' => "You cannot {$verb} your own leave request — a second authorised user is required (Z-4).",
            ]);
        }
    }
}
