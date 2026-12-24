<?php

namespace App\Services;

use App\Models\Patient;
use App\Models\User;
use App\Models\Vaccination;
use App\Models\Vaccine;
use App\Models\Visit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B5.15 — vaccination records: the patient's immunisation card.
 *
 *  record() writes one posted dose row. Dose numbers progress per
 *  vaccine (suggested = recorded + 1); doses beyond the catalogue
 *  schedule are allowed and flagged catch_up. `next_due_at` snapshots
 *  the follow-up from the vaccine's interval (D-8) — the surface a
 *  reminder engine later broadcasts. A posted same-dose row refuses
 *  (void first, then re-record — the record is append-only, D-7).
 *
 *  void() is the ONLY correction path — never an edit (F-1/D-7):
 *  posted → voided with a mandatory reason and stamps (U-1 audited,
 *  V-9 doc lock inside the tx). */
class VaccinationService
{
    /**
     * Record one administered dose on a patient.
     *
     * @param  array{vaccine_id:int, dose_no:?int, administered_at:string,
     *               visit_id:?int, vaccinator:?string, lot:?string,
     *               site:?string, adverse_note:?string}  $data
     */
    public function record(Patient $patient, array $data, User $actor): Vaccination
    {
        $vaccine = Vaccine::where('active', true)
            ->forBranch($patient->branch_id)
            ->find($data['vaccine_id'] ?? 0);
        if (! $vaccine) {
            throw ValidationException::withMessages([
                'vaccine_id' => 'This vaccine is not offered at this facility (S-7).',
            ]);
        }

        $visit = null;
        if (! empty($data['visit_id'])) {
            // The visit must belong to this patient — re-verify (S-7).
            $visit = Visit::where('patient_id', $patient->id)->find($data['visit_id']);
            if (! $visit) {
                throw ValidationException::withMessages(['visit_id' => 'Visit does not belong to this patient.']);
            }
        }

        $posted = Vaccination::where('patient_id', $patient->id)
            ->where('vaccine_id', $vaccine->id)->where('status', 'posted');

        $doseNo = (int) ($data['dose_no'] ?? 0) ?: (int) $posted->max('dose_no') + 1;
        if ($doseNo < 1) {
            throw ValidationException::withMessages(['dose_no' => 'Dose number must be at least 1.']);
        }
        if ((clone $posted)->where('dose_no', $doseNo)->exists()) {
            throw ValidationException::withMessages([
                'dose_no' => "Dose {$doseNo} is already recorded — void it first to re-record.",
            ]);
        }

        $catchUp = $doseNo > (int) $vaccine->doses_in_schedule;
        $administeredAt = \Carbon\Carbon::parse($data['administered_at']);

        // Next-due snapshot: interval applies while doses remain (D-8).
        $nextDue = ! $catchUp && $doseNo < (int) $vaccine->doses_in_schedule && $vaccine->min_interval_days
            ? $administeredAt->copy()->addDays($vaccine->min_interval_days)
            : null;

        return DB::transaction(function () use ($patient, $vaccine, $visit, $doseNo, $catchUp, $administeredAt, $nextDue, $data, $actor) {
            $row = Vaccination::create([
                'patient_id' => $patient->id,
                'vaccine_id' => $vaccine->id,
                'dose_no' => $doseNo,
                'catch_up' => $catchUp,
                'administered_at' => $administeredAt,
                'visit_id' => $visit?->id,
                'vaccinator' => $data['vaccinator'] ?? null,
                'lot' => $data['lot'] ?? null,
                'site' => $data['site'] ?? null,
                'adverse_note' => $data['adverse_note'] ?? null,
                'next_due_at' => $nextDue,
                'status' => 'posted',
            ]);

            AuditLogger::record('create', $row,
                new: [
                    'patient' => $row->patient->mrn,
                    'vaccine' => $vaccine->name, 'dose_no' => $doseNo,
                    'catch_up' => $catchUp, 'administered_at' => $administeredAt->toDateString(),
                    'next_due_at' => $nextDue?->toDateString(),
                    'visit' => $visit?->visit_number,
                ],
                module: 'visits', pageKey: 'B5.15',
                reason: "{$vaccine->name} dose {$doseNo} recorded");

            return $row;
        });
    }

    /** Void a posted dose — the only correction path (D-7/F-1). */
    public function void(Vaccination $vaccination, string $reason, User $actor): Vaccination
    {
        if (blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'A void reason is required.']);
        }

        return DB::transaction(function () use ($vaccination, $reason, $actor) {
            $doc = Vaccination::whereKey($vaccination->id)->lockForUpdate()->firstOrFail();
            if (! $doc->isPosted()) {
                throw ValidationException::withMessages(['vaccination' => 'Only a posted dose can be voided.']);
            }

            $old = ['status' => $doc->status];
            $doc->forceFill([
                'status' => 'voided',
                'voided_by' => $actor->id,
                'voided_at' => now(),
                'void_reason' => trim($reason),
            ])->save();

            AuditLogger::record('void', $doc,
                old: $old, new: ['status' => 'voided', 'void_reason' => trim($reason)],
                module: 'visits', pageKey: 'B5.15',
                reason: "Dose voided: {$reason}");

            return $doc->fresh();
        });
    }

    /** The patient's card: every catalogue vaccine × its dose cells,
     *  with posted/voided rows and due flags derived. */
    public function cardFor(Patient $patient): array
    {
        $vaccines = Vaccine::where('active', true)
            ->forBranch($patient->branch_id)
            ->orderBy('display_order')->orderBy('name')->get();

        $rows = Vaccination::where('patient_id', $patient->id)
            ->with(['vaccine:id,name,code,doses_in_schedule,min_interval_days,route,site,target_group',
                'visit:id,visit_number', 'createdBy:id,name', 'voidedBy:id,name'])
            ->orderBy('administered_at')->get()->groupBy('vaccine_id');

        $card = $vaccines->map(function (Vaccine $v) use ($rows) {
            $given = ($rows->get($v->id) ?? collect())->where('status', 'posted')->values();
            $voided = ($rows->get($v->id) ?? collect())->where('status', 'voided')->values();
            $last = $given->last();
            $nextDue = $given->whereNotNull('next_due_at')->sortBy('next_due_at')->last()?->next_due_at;

            return [
                'vaccine_id' => $v->id,
                'name' => $v->name,
                'target_group' => $v->target_group,
                'route' => $v->route,
                'site' => $v->site,
                'schedule' => $v->doses_in_schedule,
                'given' => $given->map(fn (Vaccination $r) => $this->serialize($r))->all(),
                'voided' => $voided->map(fn (Vaccination $r) => $this->serialize($r))->all(),
                'next_dose_no' => min($given->count() + 1, $v->doses_in_schedule),
                'complete' => $given->count() >= $v->doses_in_schedule,
                'next_due_at' => $last && $given->count() < $v->doses_in_schedule
                    ? $nextDue?->toDateString() : null,
            ];
        })->all();

        // Due surface: posted rows whose next_due fell on/before today
        // and the course isn't complete.
        $due = collect($card)->filter(fn ($c) => ! $c['complete'] && $c['next_due_at'] && $c['next_due_at'] <= today()->toDateString())
            ->map(fn ($c) => [
                'vaccine' => $c['name'],
                'dose_no' => $c['next_dose_no'],
                'due_at' => $c['next_due_at'],
            ])->values()->all();

        return ['card' => $card, 'due' => $due];
    }

    protected function serialize(Vaccination $r): array
    {
        return [
            'id' => $r->id,
            'dose_no' => $r->dose_no,
            'catch_up' => $r->catch_up,
            'administered_at' => $r->administered_at?->toDateString(),
            'visit' => $r->visit?->visit_number,
            'vaccinator' => $r->vaccinator ?? $r->createdBy?->name,
            'lot' => $r->lot,
            'site' => $r->site,
            'adverse_note' => $r->adverse_note,
            'next_due_at' => $r->next_due_at?->toDateString(),
            'status' => $r->status,
            'void_reason' => $r->void_reason,
            'voided_by' => $r->voidedBy?->name,
        ];
    }
}
