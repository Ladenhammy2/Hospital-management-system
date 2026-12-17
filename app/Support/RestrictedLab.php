<?php

namespace App\Support;

use App\Models\Encounter;
use App\Models\LabOrderItem;
use App\Models\LabResult;
use App\Models\LabTest;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\SecurityAlerts;
use Illuminate\Support\Facades\Session;

/** S-8/S-9/S-10/S-12 — the restricted-class gate for the lab module.
 *
 *  A test flagged `restricted` on the A6.1 master (HIV/STI class and
 *  the other S-8 categories) is masked on every lab surface: queue
 *  rows keep the row but replace the test's identity with
 *  "Restricted test" — a masked value shows only that restricted
 *  data exists (S-9). The class permission `B6.R` (view cap) unmasks
 *  it; the care-relationship dimension of S-9 is enforced by
 *  careFor() — the HMS_RULES scope-table definition: ordering or
 *  treating clinician, an open encounter for the visit, a pending
 *  order for the user's section (a lab work cap while the line is
 *  still moving), a pipeline actor who touched the record, or a
 *  record-wide (is_system) role.
 *
 *  S-10 break-glass: a user WITHOUT B6.R may open one restricted
 *  detail page for a genuine emergency — a mandatory reason, a
 *  `break_glass` audit entry, a SecurityAlerts row for the security
 *  officer (and the patient's clinician via the same audit trail —
 *  S-11 review), and a 15-minute, single-target session grant.
 *  Break-glass never unlocks write endpoints (S-10: no edits to
 *  finalised records; writes still require B6.R).
 *
 *  S-12: test names and result values of restricted classes never
 *  reach audit free-text either — auditName()/maskedValues() keep
 *  them out of the log while the record link stays intact. */
class RestrictedLab
{
    public const MASKED_NAME = 'Restricted test';

    public const MASKED_PARAMETER = 'Restricted parameter';

    public const GRANT_TTL_MINUTES = 15;

    /** Lab work caps — a pending restricted line counts as a pending
     *  order for the section of anyone holding one of these (S-9's
     *  "pending order for the user's section"). View-only caps do NOT
     *  qualify: watching a queue is not involvement in care. */
    private const BENCH_CAPS = [
        ['B6.2', 'edit'], ['B6.5', 'create'], ['B6.5', 'edit'],
        ['B6.6', 'edit'], ['B6.6', 'approve'],
        ['B6.7', 'edit'], ['B6.7', 'approve'],
        ['B6.8', 'edit'], ['B6.8', 'approve'], ['B6.11', 'edit'],
    ];

    /** Per-request memo of the open-encounter lookups (visit.user). */
    private static array $openEncounterCache = [];

    /** The class permission — view cap is the whole gate. */
    public static function allows(User $user): bool
    {
        return $user->hasPermission('B6.R', 'view');
    }

    /** Does the user hold a lab work cap that puts this order's
     *  section in their scope? */
    public static function worksLabBench(User $user): bool
    {
        foreach (static::BENCH_CAPS as [$key, $cap]) {
            if ($user->hasPermission($key, $cap)) {
                return true;
            }
        }

        return false;
    }

    /** S-9's second factor — the care relationship from the HMS_RULES
     *  scope table: involved in the patient's care NOW (ordering or
     *  treating clinician, an open encounter for the visit, a pending
     *  order for the user's section, a pipeline actor) or holding a
     *  record-wide (is_system) role. */
    public static function careFor(User $user, LabOrderItem $item): bool
    {
        $order = $item->order;

        // Ordering clinician / the encounter's treating clinician.
        if ($order?->ordered_by === $user->id
            || $order?->encounter?->doctorProfile?->staff?->user_id === $user->id) {
            return true;
        }

        // An open encounter for this visit in the user's scope — a
        // covering clinician actively consulting the patient.
        $visitId = $order?->encounter?->visit_id;
        if ($visitId !== null && static::hasOpenEncounterFor($user, (int) $visitId)) {
            return true;
        }

        // A pending order for the user's section — the line is still
        // moving through the lab pipeline the user works.
        if (static::isPendingForBench($item) && static::worksLabBench($user)) {
            return true;
        }

        // Pipeline actors already inside the episode — their own work
        // stays readable after the order closes.
        if ($item->samples->contains(
            fn ($s) => $s->collected_by === $user->id || $s->received_by === $user->id)) {
            return true;
        }
        if ($item->results->contains(fn ($r) => $r->entered_by === $user->id
            || $r->validated_by === $user->id || $r->released_by === $user->id)) {
            return true;
        }

        // A record-wide (is_system) role is itself a relationship.
        return $user->allRoles()->contains(fn ($r) => $r->is_system);
    }

    /** Still moving through the lab: not cancelled, and either not
     *  verified yet or verified with a release still outstanding. */
    private static function isPendingForBench(LabOrderItem $item): bool
    {
        if ($item->status === 'cancelled') {
            return false;
        }

        return $item->status !== 'verified'
            || $item->results->contains(
                fn ($r) => $r->status === 'final' && $r->released_at === null);
    }

    /** An open (un-ended) encounter on this visit where the user is
     *  the consulting doctor or the one who started it. */
    private static function hasOpenEncounterFor(User $user, int $visitId): bool
    {
        $key = "{$user->id}.{$visitId}";

        return static::$openEncounterCache[$key] ??= Encounter::query()
            ->where('visit_id', $visitId)
            ->whereNull('ended_at')
            ->where(fn ($q) => $q
                ->where('started_by', $user->id)
                ->orWhereHas('doctorProfile.staff', fn ($s) => $s->where('user_id', $user->id)))
            ->exists();
    }

    /** The full S-9 gate for seeing a restricted line's identity or
     *  values: class permission AND a care relationship. */
    public static function sees(?LabTest $test, User $user, LabOrderItem $item): bool
    {
        return ! $test?->restricted
            || (static::allows($user) && static::careFor($user, $item));
    }

    /** The write gate — same full gate; break-glass never writes. */
    public static function mayWrite(?LabTest $test, User $user, LabOrderItem $item): bool
    {
        return static::sees($test, $user, $item);
    }

    /** The display name for a test on an allowed surface, else the mask.
     *  Pass the order item so the S-9 care relationship is honoured. */
    public static function testName(?LabTest $test, User $user, ?LabOrderItem $item = null): ?string
    {
        if (! $test?->restricted) {
            return $test?->name;
        }
        if ($item !== null ? static::sees($test, $user, $item) : static::allows($user)) {
            return $test->name;
        }

        return static::MASKED_NAME;
    }

    /** S-12 — names never reach logs/audit free-text. */
    public static function auditName(?LabTest $test): string
    {
        return $test?->restricted ? '[restricted test]' : ($test?->name ?? '—');
    }

    /** Mask a list of result values for the audit trail of a restricted
     *  test — the count is kept, the analyte names/values are not (S-12). */
    public static function auditValues(iterable $rows): mixed
    {
        $rows = collect($rows);

        return "[restricted — {$rows->count()} analyte(s)]";
    }

    /** Break-glass: open ONE restricted detail page. The grant is a
     *  session key targeting exactly this record, 15-minute TTL —
     *  every access is re-reasoned and re-audited (S-10). */
    public static function grantBreakGlass(string $type, int $id, string $reason, User $actor): void
    {
        Session::put("lab_break_glass.{$type}.{$id}", now()->addMinutes(static::GRANT_TTL_MINUTES)->timestamp);

        AuditLogger::record('view', null, module: 'laboratory', pageKey: 'B6.R',
            new: ['break_glass' => "{$type}#{$id}", 'ttl_minutes' => static::GRANT_TTL_MINUTES],
            reason: 'BREAK-GLASS — '.$reason);

        SecurityAlerts::raise('break_glass', 'high',
            "Restricted lab record opened under break-glass ({$type} #{$id})",
            ['reason' => $reason], $actor);
    }

    /** An unexpired grant for exactly this record. */
    public static function breakGlassAllows(string $type, int $id): bool
    {
        $until = Session::get("lab_break_glass.{$type}.{$id}");

        return $until !== null && $until >= now()->timestamp;
    }

    /** The read gate for restricted detail pages: the full S-9 gate
     *  (B6.R + care relationship), or an unexpired break-glass grant
     *  on this exact record (S-10). */
    public static function mayViewDetail(?LabTest $test, User $user, string $type, int $id, ?LabOrderItem $item = null): bool
    {
        if (! $test?->restricted) {
            return true;
        }

        $item ??= $type === 'item'
            ? LabOrderItem::find($id)
            : ($type === 'result' ? LabResult::find($id)?->orderItem : null);

        if ($item !== null && static::sees($test, $user, $item)) {
            return true;
        }

        return static::breakGlassAllows($type, $id);
    }
}
