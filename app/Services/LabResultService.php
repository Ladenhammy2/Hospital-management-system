<?php

namespace App\Services;

use App\Models\LabCriticalAlert;
use App\Models\LabOrderItem;
use App\Models\LabReferenceRange;
use App\Models\LabResult;
use App\Models\LabTestParameter;
use App\Models\Patient;
use App\Models\User;
use App\Support\RestrictedLab;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B6.5–B6.7 — the result engine's write paths, all audited:
 *
 *   enter   — the tech's grid save. Each numeric value resolves its
 *             C-4 range (test-specific → parameter-default, then
 *             gender, then age band — most specific wins) and stamps
 *             flag + `ref_range_used` (D-8 snapshot). A critical flag
 *             raises a lab_critical_alerts row in the same
 *             transaction — it can't be skipped. Re-entry while the
 *             result is still `preliminary` rewrites the author's own
 *             draft (record-ownership); anything past that is an
 *             amendment, not an edit.
 *   verify  — second signature: refuses the entrant's own work (SoD),
 *             result → final, item → verified.
 *   amend   — post-verify correction (C-5): the old version is marked
 *             `amended` (values preserved, never edited), a fresh
 *             preliminary version carries the reason + amends_id and
 *             re-enters the verify → release chain.
 *   release — the C-6 gate: only released versions are visible to the
 *             chart and the report print. */
class LabResultService
{
    /** Enter (or re-enter a preliminary draft of your own). */
    public function enter(LabOrderItem $item, array $values, ?string $notes, User $actor, string $pageKey = 'B6.5'): LabResult
    {
        $test = $item->test;
        if (! $test) {
            throw ValidationException::withMessages(['values' => 'The ordered test no longer exists.']);
        }
        // S-9 — restricted writes need the full gate (B6.R + care
        // relationship) at the service choke point too, not just the
        // controller (K-4).
        if (! RestrictedLab::mayWrite($test, $actor, $item)) {
            throw ValidationException::withMessages([
                'values' => 'This restricted test needs the restricted-data permission (B6.R) and a care relationship to this patient.',
            ]);
        }
        // §3.2 phase-2 — section scoping arms on first assignment.
        \App\Support\LabScope::assertDesk($actor, $item, $pageKey);

        $parameters = $test->parameters()->with('unit')->get()->keyBy('id');
        $patient = $item->order?->encounter?->visit?->patient;

        [$rows, $errors] = $this->buildValues($parameters, $values, $patient, $test->id);
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
        if ($rows->isEmpty()) {
            throw ValidationException::withMessages([
                'values' => 'Enter at least one value — an empty grid is not a result.',
            ]);
        }

        return DB::transaction(function () use ($item, $rows, $notes, $actor, $pageKey) {
            // V-9 — serialize result writes on the order line: a second
            // writer blocks here, then sees the committed state below.
            $item = LabOrderItem::whereKey($item->id)->lockForUpdate()->firstOrFail();
            $existing = $item->latestResult();

            // State guards under the lock — a superseded or validated
            // version can never be quietly rewritten (C-5), and only
            // the author touches their own draft (record ownership).
            if ($existing && ! $existing->isPreliminary()) {
                throw ValidationException::withMessages([
                    'values' => 'This result is already validated — corrections go through Amend.',
                ]);
            }
            if ($existing && $existing->entered_by !== $actor->id) {
                throw ValidationException::withMessages([
                    'values' => "Only {$existing->enteredBy?->name} (who entered it) can revise this draft.",
                ]);
            }
            if (! in_array($item->status, ['received', 'resulted'], true)) {
                throw ValidationException::withMessages([
                    'values' => "This test is {$item->status} — only a received sample can be resulted.",
                ]);
            }

            if ($existing) {
                // Author's own preliminary draft — rewrite in place;
                // the audit carries the values being replaced (U-1).
                // S-12: restricted analytes never reach the log.
                $result = $existing;
                $old = [
                    'notes' => $existing->notes,
                    'entered_at' => $existing->entered_at?->toIso8601String(),
                    'values' => $item->test?->restricted
                        ? RestrictedLab::auditValues($existing->values)
                        : $existing->values->map(fn ($v) => [
                            'parameter' => $v->parameter?->name,
                            'value' => $v->value,
                            'flag' => $v->flag,
                        ])->all(),
                ];
                $result->update(['notes' => $notes ? trim($notes) : null, 'entered_at' => now()]);
                $action = 'update';
            } else {
                $result = LabResult::create([
                    'lab_order_item_id' => $item->id,
                    'version' => 1,
                    'status' => 'preliminary',
                    'entered_by' => $actor->id,
                    'entered_at' => now(),
                    'notes' => $notes ? trim($notes) : null,
                ]);
                $action = 'create';
                $old = null;
            }

            $this->persistValues($result, $rows, $item);

            if ($item->status === 'received') {
                $item->update(['status' => 'resulted']);
                AuditLogger::record('update', $item,
                    old: ['status' => 'received'], new: ['status' => 'resulted'],
                    module: 'laboratory', pageKey: $pageKey,
                    reason: "Result entered (v{$result->version})");
            }

            $item->order?->syncFromItems($actor, $pageKey);

            // S-12 — a restricted test's analyte names and values never
            // reach audit free-text; the record link identifies it.
            $restricted = (bool) $item->test?->restricted;
            $flags = $rows->filter(fn ($r) => $r['flag'] !== 'normal');
            $flagList = $restricted
                ? ($flags->isNotEmpty() ? ["{$flags->count()} restricted value(s)"] : [])
                : $flags->map(fn ($r) => "{$r['parameter']->name}: {$r['flag']}")->values()->all();

            AuditLogger::record($action, $result,
                old: $old ?? [],
                new: [
                    'version' => $result->version,
                    'values' => $restricted
                        ? RestrictedLab::auditValues($rows)
                        : $rows->map(fn ($r) => [
                            'parameter' => $r['parameter']->name,
                            'value' => $r['value'],
                            'flag' => $r['flag'],
                        ])->all(),
                    'entered_by' => $actor->name,
                ],
                module: 'laboratory', pageKey: $pageKey,
                reason: $flagList ? 'Result entered — flagged: '.implode(', ', $flagList) : 'Result entered');

            return $result;
        });
    }

    /** Second signature — the validator cannot be the entrant (SoD),
     *  unless the role holds the B6.6S self-validation override. */
    public function verify(LabResult $result, User $actor, string $pageKey = 'B6.6'): LabResult
    {
        // entered_by is immutable per version — the SoD check never
        // races, so it stays outside the lock.
        if (! RestrictedLab::mayWrite($result->orderItem?->test, $actor, $result->orderItem)) {
            throw ValidationException::withMessages([
                'result' => 'This restricted result needs the restricted-data permission (B6.R) and a care relationship to this patient.',
            ]);
        }
        if ($result->entered_by === $actor->id
            && ! $actor->hasPermission('B6.6S', 'approve')) {
            throw ValidationException::withMessages([
                'result' => 'The person who entered a result cannot validate it — a second signature is required.',
            ]);
        }
        // §3.2 phase-2 — validating is bench work on the item's section.
        if ($item = $result->orderItem) {
            \App\Support\LabScope::assertDesk($actor, $item, $pageKey);
        }
        $selfValidated = $result->entered_by === $actor->id;

        return DB::transaction(function () use ($result, $actor, $pageKey, $selfValidated) {
            // Lock order: item row first, then result — every writer
            // takes them in the same sequence (no deadlock, V-9).
            $item = LabOrderItem::whereKey($result->lab_order_item_id)->lockForUpdate()->firstOrFail();
            $result = LabResult::whereKey($result->id)->lockForUpdate()->firstOrFail();
            if (! $result->isPreliminary()) {
                throw ValidationException::withMessages([
                    'result' => "This result is {$result->status} — nothing to verify.",
                ]);
            }

            $result->update([
                'status' => 'final',
                'validated_by' => $actor->id,
                'validated_at' => now(),
            ]);

            $itemOld = $item->status;
            if ($itemOld === 'resulted') {
                $item->update(['status' => 'verified']);
                AuditLogger::record('update', $item,
                    old: ['status' => 'resulted'], new: ['status' => 'verified'],
                    module: 'laboratory', pageKey: $pageKey,
                    reason: "Validated (v{$result->version}) by {$actor->name}");
            }

            $item->order?->syncFromItems($actor, $pageKey);

            AuditLogger::record('update', $result,
                old: ['status' => 'preliminary'],
                new: ['status' => 'final', 'validated_by' => $actor->name],
                module: 'laboratory', pageKey: $pageKey,
                reason: 'Validated'.($selfValidated ? ' (self — B6.6S override)' : '')
                    .' — '.RestrictedLab::auditName($item->test));

            return $result;
        });
    }

    /** Post-verify correction — the old version is preserved as
     *  `amended`; a fresh preliminary version re-runs the chain. */
    public function amend(LabResult $result, array $values, string $reason, User $actor, string $pageKey = 'B6.6'): LabResult
    {
        if ($result->isPreliminary()) {
            throw ValidationException::withMessages([
                'result' => 'A preliminary draft is revised from Result Entry, not amended.',
            ]);
        }
        if ($result->status === 'amended') {
            throw ValidationException::withMessages([
                'result' => 'This version is already superseded — amend the latest version instead.',
            ]);
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'An amendment reason is required (C-5).']);
        }
        if (! RestrictedLab::mayWrite($result->orderItem?->test, $actor, $result->orderItem)) {
            throw ValidationException::withMessages([
                'result' => 'This restricted result needs the restricted-data permission (B6.R) and a care relationship to this patient.',
            ]);
        }

        $item = $result->orderItem;
        // §3.2 phase-2 — amending is bench work on the item's section.
        if ($item) {
            \App\Support\LabScope::assertDesk($actor, $item, $pageKey);
        }
        $parameters = $item->test?->parameters()->with('unit')->get()->keyBy('id') ?? collect();
        $patient = $item->order?->encounter?->visit?->patient;

        [$rows, $errors] = $this->buildValues($parameters, $values, $patient, $item->lab_test_id);
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
        if ($rows->isEmpty()) {
            throw ValidationException::withMessages([
                'values' => 'Enter at least one value — an empty grid is not a result.',
            ]);
        }

        return DB::transaction(function () use ($result, $rows, $reason, $actor, $pageKey) {
            // Lock order: item row first, then result (same as verify).
            $item = LabOrderItem::whereKey($result->lab_order_item_id)->lockForUpdate()->firstOrFail();
            $amended = LabResult::whereKey($result->id)->lockForUpdate()->firstOrFail();
            if ($amended->isPreliminary()) {
                throw ValidationException::withMessages([
                    'result' => 'A preliminary draft is revised from Result Entry, not amended.',
                ]);
            }
            if ($amended->status === 'amended') {
                throw ValidationException::withMessages([
                    'result' => 'This version is already superseded — amend the latest version instead.',
                ]);
            }
            $oldStatus = $amended->status;
            $amended->update(['status' => 'amended']);

            $new = LabResult::create([
                'lab_order_item_id' => $item->id,
                // Version computed under the item lock; the unique index
                // on (lab_order_item_id, version) is the hard backstop.
                'version' => $item->latestResult()->version + 1,
                'amends_id' => $amended->id,
                'amendment_reason' => $reason,
                'status' => 'preliminary',
                'entered_by' => $actor->id,
                'entered_at' => now(),
                'notes' => $amended->notes,
            ]);

            $this->persistValues($new, $rows, $item);

            $item->update(['status' => 'resulted']);
            $item->order?->syncFromItems($actor, $pageKey);

            AuditLogger::record('update', $amended,
                old: ['status' => $oldStatus],
                new: ['status' => 'amended', 'amended_by_version' => $new->version],
                module: 'laboratory', pageKey: $pageKey,
                reason: "Amended → v{$new->version}: {$reason}");

            AuditLogger::record('create', $new,
                new: [
                    'version' => $new->version,
                    'amends' => $amended->id,
                    'amendment_reason' => $reason,
                    'entered_by' => $actor->name,
                ],
                module: 'laboratory', pageKey: $pageKey,
                reason: "Amendment v{$new->version} of ".RestrictedLab::auditName($item->test));

            return $new;
        });
    }

    /** C-6 — release a validated result to the chart + report. */
    public function release(LabResult $result, User $actor, string $pageKey = 'B6.7'): LabResult
    {
        if (! $result->isFinal()) {
            throw ValidationException::withMessages([
                'result' => $result->isPreliminary()
                    ? 'Only a validated result can be released — verify it first.'
                    : 'This version is superseded — release the latest verified version instead.',
            ]);
        }
        if ($result->isReleased()) {
            throw ValidationException::withMessages(['result' => 'This result is already released.']);
        }
        if (! RestrictedLab::mayWrite($result->orderItem?->test, $actor, $result->orderItem)) {
            throw ValidationException::withMessages([
                'result' => 'This restricted result needs the restricted-data permission (B6.R) and a care relationship to this patient.',
            ]);
        }

        return DB::transaction(function () use ($result, $actor, $pageKey) {
            // Lock order: item row first, then result (same as verify).
            LabOrderItem::whereKey($result->lab_order_item_id)->lockForUpdate()->firstOrFail();
            $result = LabResult::whereKey($result->id)->lockForUpdate()->firstOrFail();
            if (! $result->isFinal() || $result->isReleased()) {
                throw ValidationException::withMessages([
                    'result' => 'This result can no longer be released — refresh the queue.',
                ]);
            }

            $result->update([
                'released_by' => $actor->id,
                'released_at' => now(),
            ]);

            AuditLogger::record('update', $result,
                old: ['released_at' => null],
                new: ['released_at' => now()->toIso8601String(), 'released_by' => $actor->name],
                module: 'laboratory', pageKey: $pageKey,
                reason: 'Released — '.RestrictedLab::auditName($result->orderItem?->test));

            return $result;
        });
    }

    /** Type-check the posted grid against the test's parameter map
     *  and resolve flags for numeric values. Returns [rows, errors]. */
    protected function buildValues(Collection $parameters, array $values, ?Patient $patient, int $testId): array
    {
        $rows = collect();
        $errors = [];
        $seen = [];

        foreach ($values as $i => $row) {
            $paramId = (int) ($row['parameter_id'] ?? 0);
            $parameter = $parameters->get($paramId);
            $key = "values.{$i}";

            if (! $parameter) {
                $errors["{$key}.parameter_id"] = 'That parameter is not on this test.';
                continue;
            }
            if (isset($seen[$paramId])) {
                $errors["{$key}.parameter_id"] = 'This parameter appears twice.';
                continue;
            }
            $seen[$paramId] = true;

            $raw = $row['value'] ?? null;
            if ($raw === null || (is_string($raw) && trim($raw) === '')) {
                continue;   // partial panels are legal — empty rows are skipped
            }
            $raw = is_string($raw) ? trim($raw) : $raw;

            $numeric = null;
            switch ($parameter->value_type) {
                case 'numeric':
                    if (! is_numeric($raw)) {
                        $errors["{$key}.value"] = "{$parameter->name} expects a number.";
                        continue 2;
                    }
                    $numeric = (float) $raw;
                    break;
                case 'select':
                    if (! in_array((string) $raw, $parameter->optionList(), true)) {
                        $errors["{$key}.value"] = "{$parameter->name} must be one of the test's choices.";
                        continue 2;
                    }
                    break;
                default: // text
                    $raw = mb_substr((string) $raw, 0, 200);
            }

            $range = $numeric !== null ? $this->resolveRange($parameter, $testId, $patient) : null;

            $rows->push([
                'parameter' => $parameter,
                'value' => (string) $raw,
                'value_numeric' => $numeric,
                'unit_name' => $parameter->unit?->name,
                'flag' => $this->flagFor($numeric, $range),
                'ref_range_used' => $range?->label(),
            ]);
        }

        return [$rows, $errors];
    }

    /** C-4 — pick the most specific matching range: test-specific
     *  beats parameter-default, a gendered row beats ungendered, an
     *  age-banded row beats unbounded. No match → no flagging. */
    public function resolveRange(LabTestParameter $parameter, int $testId, ?Patient $patient): ?LabReferenceRange
    {
        $ageDays = $patient?->dob ? (int) $patient->dob->diffInDays(now()) : null;
        $genderId = $patient?->gender_id;

        return $parameter->referenceRanges()
            ->where('active', true)
            ->where(fn ($q) => $q->whereNull('lab_test_id')->orWhere('lab_test_id', $testId))
            ->get()
            ->filter(function (LabReferenceRange $r) use ($genderId, $ageDays) {
                if ($r->gender_id !== null && $r->gender_id !== $genderId) {
                    return false;
                }
                $bounded = $r->age_min_days !== null || $r->age_max_days !== null;
                if ($bounded && $ageDays === null) {
                    return false;   // unknown age can't satisfy a banded rule
                }
                if ($r->age_min_days !== null && $ageDays < $r->age_min_days) {
                    return false;
                }
                if ($r->age_max_days !== null && $ageDays > $r->age_max_days) {
                    return false;
                }
                return true;
            })
            ->sortByDesc(fn (LabReferenceRange $r) =>
                ($r->lab_test_id !== null ? 4 : 0)
                + ($r->gender_id !== null ? 2 : 0)
                + (($r->age_min_days !== null || $r->age_max_days !== null) ? 1 : 0))
            ->first();
    }

    /** The flag a numeric value earns under a resolved range. */
    public function flagFor(?float $value, ?LabReferenceRange $range): string
    {
        if ($value === null || ! $range) {
            return 'normal';
        }
        if ($range->critical_low !== null && $value < (float) $range->critical_low) {
            return 'critical_low';
        }
        if ($range->critical_high !== null && $value > (float) $range->critical_high) {
            return 'critical_high';
        }
        if ($range->low !== null && $value < (float) $range->low) {
            return 'low';
        }
        if ($range->high !== null && $value > (float) $range->high) {
            return 'high';
        }
        return 'normal';
    }

    /** Write the value rows + raise critical alerts in the same
     *  transaction — C-4's "cannot be silently dismissed" half.
     *  Draft rewrites upsert in place (values are never destroyed,
     *  so an alert's target row always survives); a dropped parameter
     *  soft-deletes its row, and its alert stays open for B6.8. */
    protected function persistValues(LabResult $result, Collection $rows, LabOrderItem $item): void
    {
        $known = $result->values()->withTrashed()->get()->keyBy('lab_test_parameter_id');
        $kept = [];

        foreach ($rows as $row) {
            $fields = [
                'lab_test_parameter_id' => $row['parameter']->id,
                'value' => $row['value'],
                'value_numeric' => $row['value_numeric'],
                'unit_name' => $row['unit_name'],
                'flag' => $row['flag'],
                'ref_range_used' => $row['ref_range_used'],
            ];

            $value = $known->get($row['parameter']->id);
            if ($value) {
                if ($value->trashed()) {
                    $value->restore();
                }
                $value->update($fields);
            } else {
                $value = $result->values()->create($fields);
            }
            $kept[] = $value->id;

            // C-4 alert rollup — one OPEN alert per (item, analyte):
            // a draft rewrite of the same still-critical value is
            // deduped by the value link; a NEW version's critical on
            // an analyte already open re-points the alert at the
            // newest value and counts the recurrence instead of
            // queueing a twin row. An acknowledged alert stays closed —
            // a later critical opens a fresh episode (C-4).
            if ($value->isCritical() && ! $value->criticalAlert()->exists()) {
                $open = LabCriticalAlert::where('lab_order_item_id', $item->id)
                    ->where('lab_test_parameter_id', $row['parameter']->id)
                    ->whereNull('acknowledged_at')
                    ->lockForUpdate()->first();

                if ($open) {
                    $open->update([
                        'lab_result_value_id' => $value->id,
                        'parameter_name' => $row['parameter']->name,
                        'result_value' => $row['value'],
                        'unit_name' => $row['unit_name'],
                        'flag' => $row['flag'],
                        'occurrences' => $open->occurrences + 1,
                    ]);
                } else {
                    LabCriticalAlert::create([
                        'lab_result_value_id' => $value->id,
                        'lab_order_item_id' => $item->id,
                        'lab_test_parameter_id' => $row['parameter']->id,
                        'parameter_name' => $row['parameter']->name,
                        'result_value' => $row['value'],
                        'unit_name' => $row['unit_name'],
                        'flag' => $row['flag'],
                        'raised_at' => now(),
                    ]);
                }
            }
        }

        // Parameters dropped from the draft — soft-deleted, never
        // destroyed: their alert keeps a live FK target (C-4).
        $result->values()->whereNotIn('id', $kept)->delete();
    }
}
