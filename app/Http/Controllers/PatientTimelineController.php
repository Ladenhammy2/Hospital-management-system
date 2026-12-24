<?php

namespace App\Http\Controllers;

use App\Models\Patient;
use App\Models\Visit;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/** B5.13 — Patient Timeline / Longitudinal Record: the clinical stream —
 *  every artifact every encounter produced, across all visits, in one
 *  chronological spine. B3.5's ledger answers "when did they come?"; this
 *  answers "what happened, clinically, over time?".
 *
 *  Read-only by design (D-7) — the timeline is a projection, never a
 *  writer; each artifact links back to its real editor. Opening it is an
 *  audited PHI read (U-2). Facility-scoped through the model global
 *  scopes (S-5) — a cross-branch MRN doesn't resolve, and only this
 *  branch's encounters appear. */
class PatientTimelineController extends Controller
{
    public function index(Request $request): Response
    {
        $patient = null;
        $events = [];
        $stats = null;

        if ($request->filled('patient')) {
            $model = Patient::query()
                ->whereNull('merged_into_id')
                ->findOrFail((int) $request->query('patient'));

            $visits = Visit::query()
                ->where('patient_id', $model->id)
                ->with([
                    'doctorProfile:id,name',
                    'vitalReadings.takenBy:id,name',
                    'vitalReadings.values.type',
                    'nursingNotes.author:id,name',
                    'nursingProcedures.doneBy:id,name',
                    'encounters.doctorProfile:id,name',
                    'encounters.startedBy:id,name',
                    'encounters.consultationNotes.author:id,name',
                    'encounters.diagnoses.code:id,code,name',
                    'encounters.diagnoses.enteredBy:id,name',
                    'encounters.prescriptions.items.drug:id,name',
                    'encounters.prescriptions.prescriber:id,name',
                    'encounters.labOrders.items.test:id,name',
                    'encounters.labOrders.orderedBy:id,name',
                    'encounters.imagingOrders.items.test:id,name',
                    'encounters.imagingOrders.orderedBy:id,name',
                    'encounters.procedureOrders.items.procedure:id,name',
                    'encounters.procedureOrders.orderedBy:id,name',
                    'encounters.referralLetters.referrer:id,name',
                    'encounters.referralLetters.specialty:id,name',
                    'encounters.referralLetters.issuedBy:id,name',
                    'encounters.medicalCertificates.issuedBy:id,name',
                    'encounters.followUps.doctorProfile:id,name',
                    'encounters.followUps.recommendedBy:id,name',
                ])
                ->orderBy('arrived_at')
                ->get();

            $model->loadMissing(['allergies.severity:id,name', 'allergies.recordedBy:id,name',
                'conditions.recordedBy:id,name']);

            $events = $this->stream($visits, $model)->sortByDesc('at')->values()->all();

            $stats = [
                'visits' => $visits->count(),
                'events' => count($events),
                'diagnoses' => collect($events)->where('kind', 'diagnosis')->count(),
                'documents' => collect($events)->whereIn('kind', ['referral', 'certificate'])->count(),
            ];

            AuditLogger::record('view', $model, module: 'consultations', pageKey: 'B5.13',
                reason: "Timeline opened for {$model->mrn}");

            $patient = [
                'id' => $model->id,
                'mrn' => $model->mrn,
                'name' => $model->fullName(),
                'age' => $model->ageLabel(),
                'sex' => $model->gender?->name,
                'blood_group' => $model->bloodGroup?->name,
                'allergies' => $model->activeAllergies->map(fn ($a) => [
                    'allergen' => $a->allergenName(),
                    'severity' => $a->severity?->name,
                ])->all(),
                'conditions' => $model->currentConditions->map(fn ($c) => [
                    'name' => $c->name,
                    'status' => $c->status,
                ])->all(),
            ];
        }

        return Inertia::render('Patients/Timeline', [
            'patient' => $patient,
            'events' => $events,
            'stats' => $stats,
        ]);
    }

    /** Patient picker feed — facility-scoped; audited like every PHI
     *  search (U-2). Same shape as B3.5's so the widget is shared. */
    public function patientSearch(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));

        $rows = strlen($q) >= 2
            ? Patient::query()->whereNull('merged_into_id')
                ->where(fn ($w) => $w
                    ->where('mrn', 'like', "%{$q}%")
                    ->orWhere('first_name', 'like', "%{$q}%")
                    ->orWhere('last_name', 'like', "%{$q}%")
                    ->orWhere('phone', 'like', "%{$q}%"))
                ->orderByDesc('registered_at')
                ->limit(10)
                ->get(['id', 'mrn', 'first_name', 'middle_name', 'last_name', 'dob', 'phone'])
                ->map(fn (Patient $p) => [
                    'id' => $p->id,
                    'mrn' => $p->mrn,
                    'name' => $p->fullName(),
                    'date_of_birth' => $p->dob?->toDateString(),
                    'phone' => $p->phone,
                ])
            : collect();

        AuditLogger::record('view', null, module: 'consultations', pageKey: 'B5.13',
            reason: 'Timeline patient search: '.mb_substr($q, 0, 60));

        return response()->json(['rows' => $rows]);
    }

    /** Flatten every artifact across every visit into one event list.
     *  Each event: at / kind / title / detail / status / actor / visit. */
    private function stream($visits, Patient $patient)
    {
        $events = collect();

        // Patient-level facts — allergies & chronic conditions live off
        // the patient, not an encounter.
        foreach ($patient->allergies as $a) {
            $events->push([
                'at' => ($a->noted_on ?? $a->created_at)?->toIso8601String(),
                'kind' => 'allergy',
                'title' => 'Allergy recorded — '.$a->allergenName(),
                'detail' => collect([$a->severity?->name ? $a->severity->name.' severity' : null, $a->reaction])->filter()->implode(' · '),
                'status' => $a->status,
                'actor' => $a->recordedBy?->name,
                'visit' => null,
            ]);
        }
        foreach ($patient->conditions as $c) {
            $events->push([
                'at' => ($c->diagnosed_on ?? $c->created_at)?->toIso8601String(),
                'kind' => 'condition',
                'title' => 'Condition — '.$c->name,
                'detail' => $c->code,
                'status' => $c->status,
                'actor' => $c->recordedBy?->name,
                'visit' => null,
            ]);
        }
        // B5.15 — the immunisation card streams as patient-level events;
        // voided doses stay on the stream (D-7 honest record).
        foreach ($patient->vaccinations()->with(['vaccine:id,name', 'createdBy:id,name'])->get() as $v) {
            $events->push([
                'at' => $v->administered_at?->toIso8601String(),
                'kind' => 'vaccination',
                'title' => ($v->status === 'voided' ? 'Vaccination voided — ' : 'Vaccination — ')
                    .$v->vaccine?->name." dose {$v->dose_no}".($v->catch_up ? ' (catch-up)' : ''),
                'detail' => collect([$v->site, $v->lot ? "lot {$v->lot}" : null,
                    $v->adverse_note ? "reaction: {$v->adverse_note}" : null,
                    $v->status === 'voided' ? "void reason: {$v->void_reason}" : null])->filter()->implode(' · '),
                'status' => $v->status === 'voided' ? 'cancelled' : 'done',
                'actor' => $v->vaccinator ?? $v->createdBy?->name,
                'visit' => $v->visit_id ? ['id' => $v->visit_id, 'visit_number' => $v->visit?->visit_number] : null,
            ]);
        }

        foreach ($visits as $v) {
            $ctx = ['id' => $v->id, 'visit_number' => $v->visit_number];

            $events->push([
                'at' => $v->arrived_at?->toIso8601String(),
                'kind' => 'visit',
                'title' => "{$v->visit_number} — ".str_replace('_', ' ', $v->visit_type ?? 'visit'),
                'detail' => $v->check_in_notes,
                'status' => $v->status,
                'actor' => $v->doctorProfile?->name,
                'visit' => $ctx,
            ]);

            foreach ($v->vitalReadings as $r) {
                $events->push([
                    'at' => $r->taken_at?->toIso8601String(),
                    'kind' => 'vitals',
                    'title' => 'Vitals recorded',
                    'detail' => $r->values->sortBy('vital_sign_type_id')
                        ->map(fn ($x) => ($x->type?->name ?? '—').' '.($x->type?->renderValue($x) ?? ''))
                        ->implode(' · '),
                    'status' => null,
                    'actor' => $r->takenBy?->name,
                    'visit' => $ctx,
                ]);
            }
            foreach ($v->nursingNotes as $n) {
                $events->push([
                    'at' => $n->created_at?->toIso8601String(),
                    'kind' => 'nursing',
                    'title' => 'Nursing note'.($n->category ? " — {$n->category}" : ''),
                    'detail' => Str::limit($n->note, 140),
                    'status' => null,
                    'actor' => $n->author?->name,
                    'visit' => $ctx,
                ]);
            }
            foreach ($v->nursingProcedures as $p) {
                $events->push([
                    'at' => ($p->done_at ?? $p->created_at)?->toIso8601String(),
                    'kind' => 'nursing',
                    'title' => 'Nursing — '.$p->summary(),
                    'detail' => $p->outcome,
                    'status' => 'done',
                    'actor' => $p->doneBy?->name,
                    'visit' => $ctx,
                ]);
            }

            foreach ($v->encounters as $e) {
                $events->push([
                    'at' => $e->started_at?->toIso8601String(),
                    'kind' => 'encounter',
                    'title' => 'Consultation — '.$e->encounter_type,
                    'detail' => $e->ended_at ? 'closed '.$e->ended_at->format('H:i') : 'open',
                    'status' => $e->ended_at ? 'closed' : 'open',
                    'actor' => $e->doctorProfile?->name ?? $e->startedBy?->name,
                    'visit' => $ctx,
                ]);

                foreach ($e->consultationNotes as $n) {
                    $events->push([
                        'at' => $n->created_at?->toIso8601String(),
                        'kind' => 'note',
                        'title' => 'Clinical note'.($n->status === 'final' ? ' (signed)' : ' (draft)'),
                        'detail' => Str::limit($n->chief_complaint ?? $n->assessment ?? $n->plan, 140),
                        'status' => $n->status,
                        'actor' => $n->author?->name,
                        'visit' => $ctx,
                    ]);
                }
                foreach ($e->diagnoses as $d) {
                    $events->push([
                        'at' => $d->created_at?->toIso8601String(),
                        'kind' => 'diagnosis',
                        'title' => $d->label(),
                        'detail' => collect([$d->type, $d->notifiable ? 'notifiable' : null, $d->notes])->filter()->implode(' · '),
                        'status' => $d->status,
                        'actor' => $d->enteredBy?->name,
                        'visit' => $ctx,
                    ]);
                }
                foreach ($e->prescriptions as $rx) {
                    $events->push([
                        'at' => $rx->created_at?->toIso8601String(),
                        'kind' => 'prescription',
                        'title' => "Rx #{$rx->id} — {$rx->items->count()} item(s)",
                        'detail' => $rx->items->map(fn ($i) => $i->drugLabel())->take(3)->implode(', '),
                        'status' => $rx->status,
                        'actor' => $rx->prescriber?->name,
                        'visit' => $ctx,
                    ]);
                }
                // B8 read-back — dispensing events on this encounter's Rxs.
                foreach (\App\Models\Dispensation::where('encounter_id', $e->id)
                    ->with(['items', 'pharmacist:id,name'])->get() as $d) {
                    $events->push([
                        'at' => $d->created_at?->toIso8601String(),
                        'kind' => 'dispense',
                        'title' => "Dispensed — {$d->dispensation_number} ({$d->items->count()} item(s))",
                        'detail' => $d->items->map(fn ($i) => $i->drugLabel()
                            .($i->substitution_reason ? ' (substituted)' : ''))->take(3)->implode(', '),
                        'status' => $d->status,
                        'actor' => $d->pharmacist?->name,
                        'visit' => $ctx,
                    ]);
                }
                foreach ($e->labOrders as $o) {
                    $events->push([
                        'at' => $o->created_at?->toIso8601String(),
                        'kind' => 'lab',
                        'title' => "Lab order — {$o->items->count()} test(s)",
                        'detail' => $o->items->map(fn ($i) => ($i->test?->name ?? '?').($i->status !== 'ordered' ? " ({$i->status})" : ''))->implode(', '),
                        'status' => $o->status,
                        'actor' => $o->orderedBy?->name,
                        'visit' => $ctx,
                    ]);
                }
                foreach ($e->imagingOrders as $o) {
                    $events->push([
                        'at' => $o->created_at?->toIso8601String(),
                        'kind' => 'imaging',
                        'title' => "Imaging order — {$o->items->count()} study(ies)",
                        'detail' => $o->items->map(fn ($i) => ($i->test?->name ?? '?').($i->status !== 'ordered' ? " ({$i->status})" : ''))->implode(', '),
                        'status' => $o->status,
                        'actor' => $o->orderedBy?->name,
                        'visit' => $ctx,
                    ]);
                }
                foreach ($e->procedureOrders as $o) {
                    $events->push([
                        'at' => $o->created_at?->toIso8601String(),
                        'kind' => 'procedure',
                        'title' => "Procedure order — {$o->items->count()} item(s)",
                        'detail' => $o->items->map(fn ($i) => $i->procedure?->name)->filter()->implode(', '),
                        'status' => $o->status,
                        'actor' => $o->orderedBy?->name,
                        'visit' => $ctx,
                    ]);
                }
                foreach ($e->referralLetters as $r) {
                    $events->push([
                        'at' => ($r->sent_at ?? $r->created_at)?->toIso8601String(),
                        'kind' => 'referral',
                        'title' => "{$r->referral_number} → ".($r->referrer?->name ?? $r->facility_name ?? 'referral'),
                        'detail' => collect([$r->urgency, $r->specialty?->name])->filter()->implode(' · '),
                        'status' => $r->status,
                        'actor' => $r->issuedBy?->name,
                        'visit' => $ctx,
                    ]);
                }
                foreach ($e->medicalCertificates as $c) {
                    $events->push([
                        'at' => $c->created_at?->toIso8601String(),
                        'kind' => 'certificate',
                        'title' => "{$c->cert_number} — {$c->title}",
                        'detail' => $c->validityLabel(),
                        'status' => $c->status,
                        'actor' => $c->issuedBy?->name,
                        'visit' => $ctx,
                    ]);
                }
                foreach ($e->followUps as $f) {
                    $events->push([
                        'at' => $f->created_at?->toIso8601String(),
                        'kind' => 'followup',
                        'title' => "{$f->fol_number} — review ".$f->review_date?->format('d/m/Y'),
                        'detail' => collect([$f->reason, $f->doctorProfile?->name])->filter()->implode(' · '),
                        'status' => $f->displayStatus(),
                        'actor' => $f->recommendedBy?->name,
                        'visit' => $ctx,
                    ]);
                }
            }
        }

        return $events;
    }
}
