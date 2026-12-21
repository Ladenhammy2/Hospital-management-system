<?php

namespace App\Services;

use App\Models\CashierShift;
use App\Models\NumberSequence;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B9.8 — cashier shifts (F-6). One open shift per cashier at a time;
 *  payments/refunds bind to it at post time (ChargeService). Closing
 *  declares counted cash against the ledger-derived expectation —
 *  non-zero variance needs a reason — then a supervisor approves
 *  (Z-4, B9.8S override). Closed/approved shifts are read-only. */
class CashierShiftService
{
    /** The cashier's currently open shift (tenant-scoped), if any. */
    public function openShiftFor(User $actor): ?CashierShift
    {
        return CashierShift::where('cashier_id', $actor->id)
            ->where('status', 'open')->first();
    }

    /** The open shift money legs must bind to — F-6 is strict:
     *  no open shift, no cash moving. */
    public function requireOpenShift(User $actor): CashierShift
    {
        $shift = $this->openShiftFor($actor);
        if (! $shift) {
            throw ValidationException::withMessages([
                'shift' => 'You have no open cashier shift — open one before collecting (F-6).',
            ]);
        }

        return $shift;
    }

    /** Open a till session. One per cashier — the user row is the
     *  mutex so two concurrent opens can't both succeed (V-9). */
    public function openShift(User $actor, float $openingFloat, ?string $counter = null, ?string $note = null): CashierShift
    {
        if ($openingFloat < 0) {
            throw ValidationException::withMessages(['opening_float' => 'Opening float cannot be negative.']);
        }

        return DB::transaction(function () use ($actor, $openingFloat, $counter, $note) {
            User::whereKey($actor->id)->lockForUpdate()->firstOrFail(); // serialize opens
            if ($this->openShiftFor($actor)) {
                throw ValidationException::withMessages([
                    'shift' => 'You already have an open shift — close it before opening another.',
                ]);
            }

            $shift = CashierShift::create([
                'cashier_id' => $actor->id,
                'shift_number' => NumberSequence::next($actor->company_id, 'SHF'),
                'counter' => $counter,
                'opening_float' => $openingFloat,
                'status' => 'open',
                'note' => $note,
                'opened_at' => now(),
            ]);

            AuditLogger::record('create', $shift, new: [
                'shift' => $shift->shift_number, 'counter' => $counter,
                'opening_float' => $openingFloat, 'cashier' => $actor->name,
            ], module: 'billing', pageKey: 'B9.8', reason: 'Shift opened', user: $actor);

            return $shift;
        });
    }

    /** Close the till: the cashier declares counted cash; expected is
     *  derived from bound posted legs; a non-zero variance needs a
     *  reason. Only the owning cashier closes their own shift. */
    public function closeShift(CashierShift $shift, float $declaredCash, ?string $varianceReason, User $actor): CashierShift
    {
        // Counter/shift scope — the cashier acts only on their own
        // shift; the denied attempt is audited outside the tx.
        if ((int) $shift->cashier_id !== (int) $actor->id) {
            AuditLogger::record('denied', $shift, new: ['capability' => 'edit'],
                module: 'billing', pageKey: 'B9.8', user: $actor,
                reason: "User {$actor->name} tried to close another cashier's shift");
            throw ValidationException::withMessages([
                'shift' => 'Only the owning cashier can close this shift.',
            ]);
        }
        if ($declaredCash < 0) {
            throw ValidationException::withMessages(['declared_cash' => 'Counted cash cannot be negative.']);
        }

        return DB::transaction(function () use ($shift, $declaredCash, $varianceReason, $actor) {
            $shift = CashierShift::whereKey($shift->id)->lockForUpdate()->firstOrFail(); // V-9
            if ($shift->status !== 'open') {
                throw ValidationException::withMessages(['shift' => "Shift is {$shift->status} — already read-only (F-6)."]);
            }

            $expected = $shift->expectedCash();
            $variance = round($declaredCash - $expected, 2);
            if (abs($variance) > 0.005 && trim((string) $varianceReason) === '') {
                throw ValidationException::withMessages([
                    'variance_reason' => "Declared {$declaredCash} vs expected {$expected} — explain the {$variance} variance.",
                ]);
            }

            $old = ['status' => 'open'];
            $shift->forceFill([
                'status' => 'closed',
                'declared_cash' => $declaredCash,
                'expected_cash' => $expected,
                'variance' => $variance,
                'variance_reason' => abs($variance) > 0.005 ? trim((string) $varianceReason) : null,
                'closed_by' => $actor->id,
                'closed_at' => now(),
            ])->save();

            AuditLogger::record('update', $shift, old: $old, new: [
                'status' => 'closed', 'declared' => $declaredCash,
                'expected' => $expected, 'variance' => $variance,
            ], module: 'billing', pageKey: 'B9.8',
                reason: 'Shift closed — awaiting supervisor approval', user: $actor);

            return $shift;
        });
    }

    /** Supervisor sign-off on a closed shift (F-6). Z-4: the cashier
     *  can never approve their own till — B9.8S overrides (audit
     *  reason stamped). */
    public function approveShift(CashierShift $shift, ?string $note, User $actor): CashierShift
    {
        $self = (int) $shift->cashier_id === (int) $actor->id;
        if ($self && ! $actor->hasPermission('B9.8S', 'approve')) {
            AuditLogger::record('denied', $shift, new: ['capability' => 'approve'],
                module: 'billing', pageKey: 'B9.8', user: $actor,
                reason: 'Cashier cannot approve their own shift (Z-4)');
            throw ValidationException::withMessages([
                'approval' => 'You cannot approve your own shift — a supervisor must sign off (Z-4).',
            ]);
        }

        return DB::transaction(function () use ($shift, $note, $actor, $self) {
            $shift = CashierShift::whereKey($shift->id)->lockForUpdate()->firstOrFail(); // V-9
            if ($shift->status !== 'closed') {
                throw ValidationException::withMessages([
                    'shift' => $shift->status === 'open'
                        ? 'Shift is still open — close it first.'
                        : 'Shift is already approved.',
                ]);
            }

            $shift->forceFill([
                'status' => 'approved',
                'approved_by' => $actor->id,
                'approved_at' => now(),
                'approval_note' => $note,
            ])->save();

            AuditLogger::record('update', $shift, old: ['status' => 'closed'], new: [
                'status' => 'approved', 'variance' => (float) $shift->variance,
            ], module: 'billing', pageKey: 'B9.8',
                reason: 'Shift approved'.($self ? ' (self — B9.8S override)' : ''),
                user: $actor);

            return $shift;
        });
    }
}
