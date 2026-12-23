<?php

namespace App\Services;

use App\Models\ProcedureOrderItem;
use App\Models\Room;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B4.6 — the procedure room's write paths, all audited under
 *  module `procedures` with the desk's page key:
 *
 *   schedule    — the desk books a slot: ordered → scheduled (a
 *                 booked line belongs to the room — B5.9 cancel
 *                 already refuses past `ordered`). Scheduling again
 *                 while `scheduled` is a reschedule (old/new times
 *                 audited). A room is optional; the slot time is not.
 *   unschedule  — the desk drops a booked slot: scheduled → ordered.
 *   start       — taken into the room: scheduled (or ordered — an
 *                 unbooked start stamps an implicit slot, same as the
 *                 imaging desk's unbooked perform) → in_progress.
 *                 A consent-required procedure refuses to start
 *                 without the recorded consent flag (room-side C-11).
 *   complete    — the procedure is done: in_progress → done,
 *                 stamping performed_by/at + the outcome note the
 *                 chart reads back (C-9).
 *
 *  Pay-before-room (B5.9↔B9): the order's bill must exist before the
 *  gate can hold the action — billing runs in its own transaction so
 *  an unbilled (legacy) order leaves a payable invoice behind when
 *  the gate refuses. `assertProcedureBillSettled` then holds at
 *  schedule AND start; sponsor-papered settles by claim. */
class ProcedureRoomService
{
    /** Rooms a procedure can book — typed by what the catalogue
     *  demands: a `theatre_required` item takes a theatre or (in a
     *  pinch) a procedure room; anything else books procedure or
     *  treatment rooms, keeping theatre capacity for real OT work. */
    private const ROOM_TYPES = ['procedure', 'treatment'];
    private const THEATRE_ROOM_TYPES = ['theatre', 'procedure'];

    public function __construct(protected ChargeService $charges) {}

    /** Book (or re-book) the procedure's slot, optionally on a room. */
    public function schedule(ProcedureOrderItem $item, string $when, User $actor, ?int $roomId = null, array $consent = [], string $pageKey = 'B4.6'): ProcedureOrderItem
    {
        $at = $this->parseWhen($when);
        $room = $roomId ? Room::find($roomId) : null;
        if ($roomId && ! $room) {
            throw ValidationException::withMessages(['room_id' => 'That room does not exist here.']);
        }
        if ($room && ! in_array($room->room_type, $this->roomTypesFor($item), true)) {
            throw ValidationException::withMessages([
                'room_id' => $item->procedure?->theatre_required
                    ? "{$room->name} is a {$room->room_type} room — a theatre case books a theatre or procedure room."
                    : "{$room->name} is a {$room->room_type} room — procedures book a procedure or treatment room.",
            ]);
        }

        // B5.9↔B9 — the procedure bill must exist before the gate can
        // hold the booking; billing runs in its own transaction so an
        // unbilled (legacy) order leaves a payable invoice behind
        // when the gate refuses below.
        if ($order = $item->order) {
            $this->charges->billProcedureOrder($order->fresh(), $actor);
        }

        return DB::transaction(function () use ($item, $at, $actor, $pageKey, $room, $consent) {
            $item = ProcedureOrderItem::whereKey($item->id)->lockForUpdate()->firstOrFail();
            if (! in_array($item->status, ['ordered', 'scheduled'], true)) {
                throw ValidationException::withMessages([
                    'item' => "This procedure is {$item->status} — only a pending or booked line can be scheduled.",
                ]);
            }

            // Pay-before-room — the desk can't commit room time to an
            // unsettled patient-papered bill (same gate as imaging's).
            if ($order = $item->order) {
                $this->charges->assertProcedureBillSettled($order);
            }

            if ($room) {
                $this->assertRoomFree($room, $item, $at);
            }

            $fields = [
                'status' => 'scheduled',
                'scheduled_for' => $at,
                'scheduled_by' => $actor->id,
                'room_id' => $room?->id,
            ];
            $fields += $this->consentFields($consent, $actor);

            $old = [
                'status' => $item->status,
                'scheduled_for' => $item->scheduled_for?->toIso8601String(),
                'room' => $item->room?->name,
            ];
            $reschedule = $item->status === 'scheduled';
            $item->update($fields);
            $item->order?->syncFromItems($actor, $pageKey);

            AuditLogger::record('update', $item,
                old: $old,
                new: ['status' => 'scheduled', 'scheduled_for' => $at->toIso8601String(), 'room' => $room?->name]
                    + ($fields['consent_obtained'] ?? false ? ['consent' => 'recorded'] : []),
                module: 'procedures', pageKey: $pageKey,
                reason: ($reschedule ? 'Rescheduled' : 'Scheduled')." {$item->procedure?->name} → {$at->toIso8601String()}"
                    .($room ? " in {$room->name}" : ''));

            return $item;
        });
    }

    /** Drop a booked slot — back to the unscheduled lane. */
    public function unschedule(ProcedureOrderItem $item, User $actor, ?string $reason, string $pageKey = 'B4.6'): ProcedureOrderItem
    {
        return DB::transaction(function () use ($item, $actor, $reason, $pageKey) {
            $item = ProcedureOrderItem::whereKey($item->id)->lockForUpdate()->firstOrFail();
            if ($item->status !== 'scheduled') {
                throw ValidationException::withMessages([
                    'item' => "This procedure is {$item->status} — nothing booked to drop.",
                ]);
            }

            $old = ['status' => 'scheduled', 'scheduled_for' => $item->scheduled_for?->toIso8601String()];
            $item->update([
                'status' => 'ordered',
                'scheduled_for' => null,
                'scheduled_by' => null,
                'room_id' => null,
            ]);
            $item->order?->syncFromItems($actor, $pageKey);

            AuditLogger::record('update', $item,
                old: $old, new: ['status' => 'ordered'],
                module: 'procedures', pageKey: $pageKey,
                reason: "Slot dropped for {$item->procedure?->name}".($reason ? ": {$reason}" : ''));

            return $item;
        });
    }

    /** Take the patient in — booked or straight off the consult order.
     *  A consent-required procedure refuses without the recorded
     *  consent flag (the room-side C-11 analogue). */
    public function start(ProcedureOrderItem $item, User $actor, array $consent = [], string $pageKey = 'B4.6'): ProcedureOrderItem
    {
        // B5.9↔B9 — an unbooked start skips the booking lane, so the
        // bill check lives here too; billing runs in its own
        // transaction so an unbilled (legacy) order leaves a payable
        // invoice behind when the gate refuses below.
        if ($order = $item->order) {
            $this->charges->billProcedureOrder($order->fresh(), $actor);
        }

        return DB::transaction(function () use ($item, $actor, $pageKey, $consent) {
            $item = ProcedureOrderItem::whereKey($item->id)->lockForUpdate()->firstOrFail();
            if (! in_array($item->status, ['ordered', 'scheduled'], true)) {
                throw ValidationException::withMessages([
                    'item' => "This procedure is {$item->status} — only a pending or booked line can start.",
                ]);
            }

            // Pay-before-room — the absolute hard stop: the procedure
            // can't begin while a patient-papered bill is unsettled.
            if ($order = $item->order) {
                $this->charges->assertProcedureBillSettled($order);
            }

            $fields = $this->consentFields($consent, $actor);
            $consentOk = ($fields['consent_obtained'] ?? $item->consent_obtained) === true;
            if ($item->procedure?->consent_required && ! $consentOk) {
                throw ValidationException::withMessages([
                    'consent' => 'Consent-required procedure — record the patient\'s consent before starting.',
                ]);
            }

            $old = ['status' => $item->status];
            $item->update($fields + [
                'status' => 'in_progress',
                'scheduled_for' => $item->scheduled_for ?? now(),
                'scheduled_by' => $item->scheduled_by ?? $actor->id,
                'started_by' => $actor->id,
                'started_at' => now(),
            ]);
            $item->order?->syncFromItems($actor, $pageKey);

            AuditLogger::record('update', $item,
                old: $old,
                new: ['status' => 'in_progress', 'started_by' => $actor->name],
                module: 'procedures', pageKey: $pageKey,
                reason: "Started {$item->procedure?->name}");

            return $item;
        });
    }

    /** Finish — stamp the performer + the outcome note the chart reads;
     *  B4.10 materials[] deduct the consumables in the same tx. */
    public function complete(ProcedureOrderItem $item, ?string $note, User $actor, string $pageKey = 'B4.6', array $materials = []): ProcedureOrderItem
    {
        return DB::transaction(function () use ($item, $note, $actor, $pageKey, $materials) {
            $item = ProcedureOrderItem::whereKey($item->id)->lockForUpdate()->firstOrFail();
            if ($item->status !== 'in_progress') {
                throw ValidationException::withMessages([
                    'item' => "This procedure is {$item->status} — only a started procedure can be completed.",
                ]);
            }

            $old = ['status' => 'in_progress'];
            $item->update([
                'status' => 'done',
                'performed_by' => $actor->id,
                'performed_at' => now(),
                'perform_note' => ($n = trim((string) $note)) !== '' ? mb_substr($n, 0, 500) : null,
            ]);
            $item->order?->syncFromItems($actor, $pageKey);

            // B4.10 — the usage receipt posts inside the same tx: the
            // item flips done only with its ledger legs (V-9). Empty
            // materials = "no consumables used" — never blocks.
            if (! empty($materials)) {
                app(ProcedureConsumableService::class)
                    ->recordUsage($item, $materials, $actor);
            }
            // B4.10↔B9 — the bill tracks actuals: billed package lines
            // adjust to the confirmed usage (a line submitted at zero,
            // or no materials at all, credits its package charge).
            app(ChargeService::class)->reconcileProcedureConsumables($item, $actor);

            AuditLogger::record('update', $item,
                old: $old,
                new: ['status' => 'done', 'performed_by' => $actor->name],
                module: 'procedures', pageKey: $pageKey,
                reason: "Completed {$item->procedure?->name}");

            return $item;
        });
    }

    /** The room types this item may book — public so the controller's
     *  picker filter and the service stay on the same rule. */
    public function roomTypesFor(ProcedureOrderItem $item): array
    {
        return $item->procedure?->theatre_required
            ? self::THEATRE_ROOM_TYPES
            : self::ROOM_TYPES;
    }

    /** Consent fields from a desk submission — only meaningful on a
     *  consent-required line; a recorded flag stamps who + when. */
    private function consentFields(array $consent, User $actor): array
    {
        if (empty($consent['consent_obtained'])) {
            return [];
        }

        return [
            'consent_obtained' => true,
            'consent_note' => ($n = trim((string) ($consent['consent_note'] ?? ''))) !== ''
                ? mb_substr($n, 0, 300) : null,
            'consent_by' => $actor->id,
            'consent_at' => now(),
        ];
    }

    /** No second booking may overlap the room's slot window. */
    private function assertRoomFree(Room $room, ProcedureOrderItem $item, \Carbon\CarbonInterface $at): void
    {
        $minutes = max(1, (int) ($item->procedure?->duration_minutes ?? 30));
        $end = $at->copy()->addMinutes($minutes);

        $clash = ProcedureOrderItem::query()
            ->where('room_id', $room->id)
            ->whereKeyNot($item->id)
            ->whereIn('status', ['scheduled', 'in_progress'])
            ->whereNotNull('scheduled_for')
            ->with('procedure:id,duration_minutes')
            ->get()
            ->first(function (ProcedureOrderItem $other) use ($at, $end) {
                $oStart = $other->scheduled_for;
                $oEnd = $oStart->copy()->addMinutes(max(1, (int) ($other->procedure?->duration_minutes ?? 30)));

                return $oStart < $end && $at < $oEnd;   // half-open overlap
            });

        if ($clash) {
            throw ValidationException::withMessages([
                'room_id' => "{$room->name} is booked {$clash->scheduled_for?->format('d/m H:i')} — pick another slot or room.",
            ]);
        }
    }

    private function parseWhen(string $when): \Carbon\CarbonInterface
    {
        try {
            return \Carbon\Carbon::parse($when);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['scheduled_for' => 'Not a recognisable date/time.']);
        }
    }
}
