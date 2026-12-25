<?php

namespace App\Http\Controllers;

use App\Models\AdministrationRoute;
use App\Models\Frequency;
use App\Models\PrescriptionItem;
use App\Models\Visit;
use App\Services\AuditLogger;
use App\Services\ConsultationService;
use App\Support\RestrictedLab;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B5.2 — the consultation chart: the anchor page every other B5
 *  slice docks into. This ships the shell — patient banner, the
 *  open encounter, and the full read-only context rail of everything
 *  the lane produced (complaint, triage note, vitals with
 *  out-of-range flags, nursing notes, procedures, pending tasks).
 *  SOAP/diagnoses/orders land in B5.3+; sign-off is the worklist's
 *  complete. */
class ConsultationController extends Controller
{
    public function show(Visit $visit): Response
    {
        // Bindings resolve pre-tenant-context — re-verify the visit
        // exists under the resolved scope before rendering PHI (S-7).
        abort_unless(Visit::whereKey($visit->id)->exists(), 404);

        AuditLogger::record('view', $visit, module: 'consultations', pageKey: 'B5.2',
            reason: "Consultation chart viewed for {$visit->visit_number}");

        $user = \Auth::user();
        $visit->loadMissing([
            'patient:id,mrn,first_name,middle_name,last_name,dob,gender_id,blood_group_id',
            'patient.gender:id,name',
            'patient.bloodGroup:id,name',
            // C-1/C-2 — the permanent safety lists, on the banner.
            'patient.activeAllergies' => fn ($q) => $q->with(['allergen:id,name,category', 'severity:id,name']),
            'patient.currentConditions',
            'doctorProfile:id,name',
            'prioritySetBy:id,name',
            'queueTokens' => fn ($q) => $q->whereDate('queue_date', now()->toDateString())
                ->where('service_point', 'consultation'),
            'encounters' => fn ($q) => $q->latest('id')
                ->with(['doctorProfile:id,name,staff_id',
                    'doctorProfile.staff:id,user_id', 'startedBy:id,name']),
            'encounters.consultationNotes' => fn ($q) => $q->orderByDesc('id')
                ->with(['author:id,name', 'signedBy:id,name', 'addenda.author:id,name']),
            'encounters.diagnoses' => fn ($q) => $q->orderBy('status')
                ->orderBy('rank')->orderBy('id')
                ->with(['code:id,code,name', 'enteredBy:id,name', 'withdrawnBy:id,name']),
            'encounters.prescriptions' => fn ($q) => $q->orderByDesc('id')
                ->with(['prescriber:id,name', 'signedBy:id,name', 'cancelledBy:id,name']),
            'encounters.prescriptions.items' => fn ($q) => $q->orderBy('id')
                ->with(['drug.dosageForm:id,name', 'drug.allergens:id,name',
                    'frequency:id,name,code', 'route:id,name,code',
                    'diagnosis:id,diagnosis_code_id,other_diagnosis', 'diagnosis.code:id,code,name']),
            'encounters.labOrders' => fn ($q) => $q->orderByDesc('id')
                ->with(['orderedBy:id,name', 'cancelledBy:id,name']),
            'encounters.labOrders.items' => fn ($q) => $q->orderBy('id')
                ->with(['test:id,name,code,lab_section_id,specimen_type_id,fasting_required,restricted,price',
                    'test.section:id,name', 'test.specimenType:id,name',
                    'diagnosis:id,diagnosis_code_id,other_diagnosis', 'diagnosis.code:id,code,name']),
            'encounters.imagingOrders' => fn ($q) => $q->orderByDesc('id')
                ->with(['orderedBy:id,name', 'cancelledBy:id,name']),
            'encounters.imagingOrders.items' => fn ($q) => $q->orderBy('id')
                ->with(['test:id,name,code,imaging_modality_id,body_region_id,uses_contrast,price',
                    'test.modality:id,name,ionizing', 'test.bodyRegion:id,name',
                    'diagnosis:id,diagnosis_code_id,other_diagnosis', 'diagnosis.code:id,code,name']),
            'encounters.procedureOrders' => fn ($q) => $q->orderByDesc('id')
                ->with(['orderedBy:id,name', 'cancelledBy:id,name']),
            'encounters.procedureOrders.items' => fn ($q) => $q->orderBy('id')
                ->with(['procedure:id,name,code,category,theatre_required,consent_required,duration_minutes,price',
                    'diagnosis:id,diagnosis_code_id,other_diagnosis', 'diagnosis.code:id,code,name',
                    'room:id,name', 'scheduledBy:id,name', 'startedBy:id,name',
                    'performedBy:id,name',
                    'records:id,procedure_order_item_id,doc_type,version,status,technique,findings,outcome,complications,reported_by,reported_at,approved_by,approved_at',
                    'records.reportedBy:id,name', 'records.approvedBy:id,name',
                    'consentDocuments:id,procedure_order_item_id']),
            'encounters.referralLetters' => fn ($q) => $q->orderByDesc('id')
                ->with(['referrer:id,name,facility_level', 'specialty:id,name',
                    'referralReason:id,name', 'issuedBy:id,name', 'cancelledBy:id,name']),
            'encounters.medicalCertificates' => fn ($q) => $q->orderByDesc('id')
                ->with(['template:id,name', 'issuedBy:id,name', 'cancelledBy:id,name']),
            'encounters.followUps' => fn ($q) => $q->orderByDesc('id')
                ->with(['doctorProfile:id,name', 'appointment:id,appointment_number,status,appointment_date,start_time',
                    'recommendedBy:id,name', 'cancelledBy:id,name']),
            'vitalReadings' => fn ($q) => $q->orderByDesc('taken_at')
                ->with(['values.type', 'takenBy:id,name']),
            'nursingNotes' => fn ($q) => $q->orderByDesc('created_at')
                ->with('author:id,name'),
            'nursingProcedures' => fn ($q) => $q->orderByDesc('done_at')
                ->with('doneBy:id,name'),
            'nursingTasks' => fn ($q) => $q->orderByDesc('due_at')
                ->with('doneBy:id,name'),
        ]);

        $vitals = $visit->vitalReadings->map(fn ($r) => [
            'id' => $r->id,
            'taken_at' => $r->taken_at?->toIso8601String(),
            'taken_by' => $r->takenBy?->name,
            'note' => $r->note,
            'values' => $r->values->sortBy('vital_sign_type_id')->values()
                ->map(fn ($v) => [
                    'name' => $v->type?->name ?? '—',
                    'unit' => $v->type?->unit,
                    'display' => $v->type?->renderValue($v),
                    'out_of_range' => $v->type?->isOutOfRange($v) ?? false,
                ])->all(),
        ])->all();

        // The latest encounter — open or closed. A finished chart
        // stays readable; the payload's `open` flag is what locks
        // every composer (D-7).
        $encounter = $visit->encounters()->latest('id')->first();
        $token = $visit->queueTokens->first();

        // A8.24 money preview for the prescription list: a signed Rx
        // shows its POSTED bill lines (the snapshot the cashier sees);
        // a draft shows the live pricebook estimate — the patient's
        // category row wins over the generic, latest effective wins.
        $rxItems = $encounter ? $encounter->prescriptions->flatMap->items : collect();
        $billLines = \App\Models\InvoiceItem::where('source_type', 'prescription_item')
            ->whereIn('source_id', $rxItems->pluck('id')->all())
            ->get()->keyBy('source_id');
        $catId = $visit->patient?->patient_category_id;
        $generic = [];
        $byCategory = [];
        foreach (\App\Models\DrugPrice::whereIn('drug_id', $rxItems->pluck('drug_id')->filter()->unique())
            ->where('status', 'approved')->where('effective_from', '<=', now())
            ->orderByDesc('effective_from')->orderByDesc('id')
            ->get(['drug_id', 'patient_category_id', 'price']) as $p) {
            if ($p->patient_category_id === null) {
                $generic[$p->drug_id] ??= (float) $p->price;
            } else {
                $byCategory[$p->drug_id][$p->patient_category_id] ??= (float) $p->price;
            }
        }
        $rxPrice = fn (?int $drugId) => $drugId && $catId && isset($byCategory[$drugId][$catId])
            ? $byCategory[$drugId][$catId]
            : ($drugId ? ($generic[$drugId] ?? null) : null);

        // B5.7↔B9 — each lab order's bill status: the chart shows
        // "awaiting payment" until the cashier settles it (pay-before-
        // collect, same gate as the Rx meds bill).
        $labBills = $encounter
            ? \App\Models\Invoice::where('source_type', 'lab_order')
                ->whereIn('source_id', $encounter->labOrders->pluck('id')->all())
                ->get()->keyBy('source_id')
            : collect();

        // B5.8↔B9 — same gate for imaging: the chart shows each
        // requisition's bill status until the desk's booking gate
        // can hold it.
        $imagingBills = $encounter
            ? \App\Models\Invoice::where('source_type', 'imaging_order')
                ->whereIn('source_id', $encounter->imagingOrders->pluck('id')->all())
                ->get()->keyBy('source_id')
            : collect();

        // B5.9↔B9 — same gate for procedures: the chart shows each
        // requisition's bill status until the room's gate can hold it.
        $procedureBills = $encounter
            ? \App\Models\Invoice::where('source_type', 'procedure_order')
                ->whereIn('source_id', $encounter->procedureOrders->pluck('id')->all())
                ->get()->keyBy('source_id')
            : collect();

        return Inertia::render('Visits/Consult', [
            'visit' => [
                'id' => $visit->id,
                'visit_number' => $visit->visit_number,
                'status' => $visit->status,
                'visit_type' => $visit->visit_type,
                'arrived_at' => $visit->arrived_at?->format('H:i'),
                'priority' => $visit->priority,
                'priority_note' => $visit->priority_note,
                'priority_set_by' => $visit->prioritySetBy?->name,
                'complaint' => $visit->check_in_notes,
                'triage_note' => $visit->triage_notes,
                'token' => $token?->label(),
            ],
            'patient' => $visit->patient ? [
                'id' => $visit->patient->id,
                'name' => $visit->patient->fullName(),
                'mrn' => $visit->patient->mrn,
                'sex' => $visit->patient->gender?->name,
                'age' => $visit->patient->ageLabel(),
                'blood_group' => $visit->patient->bloodGroup?->name,
                // C-1 — the warning the whole chart orbits.
                'allergies' => $visit->patient->activeAllergies->map(fn ($a) => [
                    'allergen' => $a->allergenName(),
                    'category' => $a->allergen?->category,
                    'severity' => $a->severity?->name,
                    'reaction' => $a->reaction,
                ])->all(),
                'conditions' => $visit->patient->currentConditions->map(fn ($c) => [
                    'name' => $c->name,
                    'status' => $c->status,
                ])->all(),
            ] : null,
            'doctor' => $visit->doctorProfile?->name,
            'encounter' => $encounter ? [
                'id' => $encounter->id,
                'type' => $encounter->encounter_type,
                'doctor' => $encounter->doctorProfile?->name,
                'started_by' => $encounter->startedBy?->name,
                'started_at' => $encounter->started_at?->toIso8601String(),
                'ended_at' => $encounter->ended_at?->toIso8601String(),
                'open' => $encounter->isOpen(),
                // B5.3 — the encounter's SOAP notes, newest first.
                'notes' => $encounter->consultationNotes->map(fn ($n) => [
                    'id' => $n->id,
                    'status' => $n->status,
                    'author_id' => $n->author_id,
                    'author' => $n->author?->name,
                    'chief_complaint' => $n->chief_complaint,
                    'examination' => $n->examination,
                    'assessment' => $n->assessment,
                    'plan' => $n->plan,
                    'signed_by' => $n->signedBy?->name,
                    'signed_at' => $n->signed_at?->toIso8601String(),
                    'created_at' => $n->created_at?->toIso8601String(),
                    'updated_at' => $n->updated_at?->toIso8601String(),
                    'addenda' => $n->addenda->map(fn ($a) => [
                        'id' => $a->id,
                        'note' => $a->note,
                        'author' => $a->author?->name,
                        'at' => $a->created_at?->toIso8601String(),
                    ])->all(),
                ])->all(),
                // B5.4 — the encounter's diagnosis list (active first).
                'diagnoses' => $encounter->diagnoses->map(fn ($d) => [
                    'id' => $d->id,
                    'label' => $d->label(),
                    'code_id' => $d->diagnosis_code_id,
                    'other' => $d->other_diagnosis,
                    'type' => $d->type,
                    'rank' => $d->rank,
                    'notes' => $d->notes,
                    'notifiable' => $d->notifiable,
                    'status' => $d->status,
                    'entered_by' => $d->enteredBy?->name,
                    'created_at' => $d->created_at?->toIso8601String(),
                    'withdrawn_by' => $d->withdrawnBy?->name,
                    'withdrawn_at' => $d->withdrawn_at?->toIso8601String(),
                    'withdrawn_reason' => $d->withdrawn_reason,
                ])->all(),
                // B5.6 — the encounter's prescriptions with their items.
                'prescriptions' => $encounter->prescriptions->map(fn ($rx) => [
                    'id' => $rx->id,
                    'status' => $rx->status,
                    'prescriber_id' => $rx->prescriber_id,
                    'prescriber' => $rx->prescriber?->name,
                    'signed_by' => $rx->signedBy?->name,
                    'signed_at' => $rx->signed_at?->toIso8601String(),
                    'cancelled_by' => $rx->cancelledBy?->name,
                    'cancelled_reason' => $rx->cancelled_reason,
                    'items' => $rx->items->map(function ($i) use ($billLines, $rxPrice) {
                        // B8 read-back — what actually left the shelf on
                        // this line (substitutes show the dispensed drug).
                        $dispensed = \App\Models\DispensationItem::where('prescription_item_id', $i->id)
                            ->with('drug:id,name,strength,dosage_form_id', 'drug.dosageForm:id,name')
                            ->orderByDesc('id')->first();

                        // Posted bill line beats the live estimate.
                        $billLine = $billLines[$i->id] ?? null;
                        $unit = $billLine ? (float) $billLine->unit_price : $rxPrice($i->drug_id);

                        return [
                            'id' => $i->id,
                            'drug' => $i->drugLabel(),
                            'drug_id' => $i->drug_id,
                            'other_drug' => $i->other_drug,
                            'dose' => $i->doseLine(),
                            'dose_amount' => $i->dose_amount !== null ? (float) $i->dose_amount : null,
                            'dose_unit' => $i->dose_unit,
                            'frequency' => $i->frequency?->code ?? $i->frequency?->name,
                            'duration_days' => $i->duration_days,
                            'quantity_unit' => $i->quantity_unit,
                            'route' => $i->route?->name,
                            'sig' => $i->sig,
                            'unit_price' => $unit,
                            'price_source' => $billLine ? 'billed' : 'estimate',
                            'line_total' => $unit !== null ? round($unit * (float) $i->quantity, 2) : null,
                            'controlled' => (bool) $i->drug?->controlled,
                            'allergy_conflict' => $i->allergy_conflict,
                            'pregnancy_flag' => $i->pregnancy_flag,
                            'unchecked' => $i->unchecked,
                            'interaction_flag' => $i->interaction_flag,
                            'interaction_note' => $i->interaction_note,
                            'contraindication_flag' => $i->contraindication_flag,
                            'contraindication_note' => $i->contraindication_note,
                            'override_reason' => $i->override_reason,
                            'indication' => $i->diagnosis?->label(),
                            'quantity' => (float) $i->quantity,
                            'dispensed_qty' => (float) $i->dispensed_qty,
                            'dispensed' => $dispensed ? [
                                'drug' => $dispensed->drugLabel(),
                                'status' => $dispensed->status,
                                'quantity' => (float) $dispensed->quantity,
                                'substituted' => $dispensed->substitution_reason !== null,
                                'counselling_note' => $dispensed->counselling_note,
                            ] : null,
                        ];
                    })->all(),
                ])->all(),
                // B5.7 — the lab requisitions and their per-test status.
                'lab_orders' => $encounter->labOrders->map(fn ($o) => [
                    'id' => $o->id,
                    'status' => $o->status,
                    'priority' => $o->priority,
                    'ordered_by' => $o->orderedBy?->name,
                    'ordered_at' => $o->ordered_at?->toIso8601String(),
                    'clinical_note' => $o->clinical_note,
                    'bill' => ($b = $labBills[$o->id] ?? null) ? [
                        'invoice' => $b->invoice_number,
                        'status' => $b->status,
                        'total' => (float) $b->total,
                    ] : null,
                    'cancelled_by' => $o->cancelledBy?->name,
                    'cancelled_reason' => $o->cancelled_reason,
                    'items' => $o->items->map(function ($i) use ($user, $o, $encounter) {
                        // S-9 — restricted test identity + result values
                        // need B6.R AND a care relationship (the orderer,
                        // the treating clinician, an open encounter for
                        // the visit, the bench on a pending line, or a
                        // pipeline actor). Ordering alone is not enough —
                        // the class permission is still required.
                        $i->setRelation('order', $o->setRelation('encounter', $encounter));
                        $restricted = (bool) $i->test?->restricted;
                        $canRestricted = RestrictedLab::sees($i->test, $user, $i);

                        return [
                        'id' => $i->id,
                        'test' => $canRestricted ? $i->test?->name : RestrictedLab::MASKED_NAME,
                        'code' => $canRestricted ? $i->test?->code : null,
                        // The list price billed at F-3 — masked with the
                        // name for restricted tests (S-9).
                        'price' => $canRestricted && $i->test?->price !== null
                            ? (float) $i->test->price : null,
                        'restricted' => $restricted,
                        'consent_obtained' => (bool) $i->consent_obtained,
                        'section' => $i->test?->section?->name,
                        'specimen' => $i->test?->specimenType?->name,
                        'fasting' => (bool) $i->test?->fasting_required,
                        'status' => $i->status,
                        'indication' => $i->diagnosis?->label(),
                        'cancelled_reason' => $i->cancelled_reason,
                        // C-6 — only released versions are clinician-visible.
                        'result' => $canRestricted && ($r = $i->releasedResult()) ? [
                            'id' => $r->id,
                            'version' => $r->version,
                            'released_at' => $r->released_at?->format('d/m H:i'),
                            'released_by' => $r->releasedBy?->name,
                            'validated_by' => $r->validatedBy?->name,
                            'values' => $r->values->map(fn ($v) => [
                                'parameter' => $v->parameter?->name,
                                'value' => $v->value,
                                'unit' => $v->unit_name,
                                'flag' => $v->flag,
                                'range' => $v->ref_range_used,
                            ])->values()->all(),
                        ] : null,
                        ];
                    })->all(),
                ])->all(),
                // B5.8 — the imaging requisitions: side + the safety
                // flags the radiographer reads at protocol time.
                'imaging_orders' => $encounter->imagingOrders->map(fn ($o) => [
                    'id' => $o->id,
                    'status' => $o->status,
                    'priority' => $o->priority,
                    'ordered_by' => $o->orderedBy?->name,
                    'ordered_at' => $o->ordered_at?->toIso8601String(),
                    'clinical_note' => $o->clinical_note,
                    'bill' => ($b = $imagingBills[$o->id] ?? null) ? [
                        'invoice' => $b->invoice_number,
                        'status' => $b->status,
                        'total' => (float) $b->total,
                    ] : null,
                    'cancelled_by' => $o->cancelledBy?->name,
                    'cancelled_reason' => $o->cancelled_reason,
                    'items' => $o->items->map(fn ($i) => [
                        'id' => $i->id,
                        'test' => $i->test?->name,
                        'code' => $i->test?->code,
                        'modality' => $i->test?->modality?->name,
                        'region' => $i->test?->bodyRegion?->name,
                        'uses_contrast' => (bool) $i->test?->uses_contrast,
                        // The list price the imaging charge seeds from
                        // (F-3 analogue — flat catalogue column).
                        'price' => $i->test?->price !== null ? (float) $i->test->price : null,
                        'side' => $i->side,
                        'contrast_flag' => (bool) $i->contrast_flag,
                        'pregnancy_flag' => (bool) $i->pregnancy_flag,
                        'status' => $i->status,
                        'indication' => $i->diagnosis?->label(),
                        'cancelled_reason' => $i->cancelled_reason,
                        // The PACS viewer link — the desk pushes it via
                        // B7.4; the clinician opens the study in the
                        // imaging node's own viewer.
                        'pacs_url' => $i->pacs_url,
                        // C-6 analogue — only the approved report version
                        // is clinician-visible; earlier statuses show the
                        // pipeline position, never report body.
                        'report' => ($r = $i->currentReport()) && $r->isApproved() ? [
                            'id' => $r->id,
                            'version' => $r->version,
                            'approved_at' => $r->approved_at?->format('d/m/Y H:i'),
                            'approved_by' => $r->approvedBy?->name,
                            'reported_by' => $r->reportedBy?->name,
                            'technique' => $r->technique,
                            'findings' => $r->findings,
                            'impression' => $r->impression,
                            // B7.4↔chart — attached images read back for
                            // viewers holding the image permission
                            // (filenames + ids only; the binary still
                            // rides the scoped B7.4 download route).
                            'images' => $user->hasPermission('B7.4', 'view')
                                ? $r->images->map(fn ($im) => [
                                    'id' => $im->id,
                                    'name' => $im->original_name,
                                ])->all()
                                : [],
                        ] : null,
                    ])->all(),
                ])->all(),
                // B5.9 — the procedure requisitions: site + anesthesia
                // per line, the consent flag surfacing for the room.
                'procedure_orders' => $encounter->procedureOrders->map(fn ($o) => [
                    'id' => $o->id,
                    'status' => $o->status,
                    'priority' => $o->priority,
                    'requested_for' => $o->requested_for?->toDateString(),
                    'ordered_by' => $o->orderedBy?->name,
                    'ordered_at' => $o->ordered_at?->toIso8601String(),
                    'clinical_note' => $o->clinical_note,
                    'bill' => ($b = $procedureBills[$o->id] ?? null) ? [
                        'invoice' => $b->invoice_number,
                        'status' => $b->status,
                        'total' => (float) $b->total,
                    ] : null,
                    'cancelled_by' => $o->cancelledBy?->name,
                    'cancelled_reason' => $o->cancelled_reason,
                    'items' => $o->items->map(fn ($i) => [
                        'id' => $i->id,
                        'procedure' => $i->procedure?->name,
                        'code' => $i->procedure?->code,
                        'category' => $i->procedure?->category,
                        'theatre' => (bool) $i->procedure?->theatre_required,
                        'consent' => (bool) $i->procedure?->consent_required,
                        // The catalogue list price — same flat-column
                        // read as the lab/imaging lines (F-3 analogue).
                        'price' => $i->procedure?->price !== null ? (float) $i->procedure->price : null,
                        'site' => $i->site,
                        'anesthesia' => $i->anesthesia,
                        'status' => $i->status,
                        'indication' => $i->diagnosis?->label(),
                        'cancelled_reason' => $i->cancelled_reason,
                        // B4.6↔chart — the room pipeline reads back on the
                        // order line: slot/room, who started, who finished,
                        // and the outcome note.
                        'scheduled_for' => $i->scheduled_for?->format('d/m H:i'),
                        'room' => $i->room?->name,
                        'consent_obtained' => (bool) $i->consent_obtained,
                        // B4.11 — count only on the chart (the scans
                        // themselves open at the record desk).
                        'consent_docs' => $i->consentDocuments->count(),
                        'started_by' => $i->startedBy?->name,
                        'started_at' => $i->started_at?->format('d/m H:i'),
                        'performed_by' => $i->performedBy?->name,
                        'performed_at' => $i->performed_at?->format('d/m H:i'),
                        'perform_note' => $i->perform_note,
                        // B4.8↔chart — C-6 analogue: only APPROVED record
                        // versions are clinician-visible; `documented`
                        // already shows the pipeline position, never the
                        // record body.
                        'records' => $i->records->filter(fn ($r) => $r->isApproved())
                            ->sortBy('doc_type')->map(fn ($r) => [
                                'id' => $r->id,
                                'doc_type' => $r->doc_type,
                                'version' => $r->version,
                                'approved_at' => $r->approved_at?->format('d/m/Y H:i'),
                                'approved_by' => $r->approvedBy?->name,
                                'reported_by' => $r->reportedBy?->name,
                                'technique' => $r->technique,
                                'findings' => $r->findings,
                                'outcome' => $r->outcome,
                                'complications' => $r->complications,
                            ])->values()->all(),
                    ])->all(),
                ])->all(),
                // B5.10 — referral letters issued from this encounter.
                'referral_letters' => $encounter->referralLetters->map(fn ($r) => [
                    'id' => $r->id,
                    'number' => $r->referral_number,
                    'status' => $r->status,
                    'urgency' => $r->urgency,
                    'to' => $r->facilityLabel(),
                    'specialty' => $r->specialty?->name,
                    'reason' => $r->referralReason?->name ?? $r->reason,
                    'reason_detail' => $r->referralReason ? $r->reason : null,
                    'clinical_summary' => $r->clinical_summary,
                    'diagnoses' => $r->diagnosis_snapshot ?? [],
                    'issued_by' => $r->issuedBy?->name,
                    'sent_at' => $r->sent_at?->toIso8601String(),
                    'responded_at' => $r->responded_at?->toIso8601String(),
                    'cancelled_by' => $r->cancelledBy?->name,
                    'cancellation_reason' => $r->cancellation_reason,
                ])->all(),
                // B5.11 — certificates / sick notes issued here.
                'certificates' => $encounter->medicalCertificates->map(fn ($c) => [
                    'id' => $c->id,
                    'number' => $c->cert_number,
                    'status' => $c->status,
                    'type' => $c->typeLabel(),
                    'title' => $c->title,
                    'validity' => $c->validityLabel(),
                    'body' => $c->body,
                    'diagnoses' => $c->diagnosis_snapshot ?? [],
                    'template' => $c->template?->name,
                    'issued_by' => $c->issuedBy?->name,
                    'issued_at' => $c->created_at?->toIso8601String(),
                    'cancelled_by' => $c->cancelledBy?->name,
                    'cancellation_reason' => $c->cancellation_reason,
                ])->all(),
                // B5.12 — review plans recommended here; `done`
                // derives from the linked appointment completing.
                'follow_ups' => $encounter->followUps->map(fn ($f) => [
                    'id' => $f->id,
                    'number' => $f->fol_number,
                    'status' => $f->displayStatus(),
                    'stored_status' => $f->status,
                    'review_date' => $f->review_date?->toDateString(),
                    'interval_days' => $f->interval_days,
                    'reason' => $f->reason,
                    'instructions' => $f->instructions,
                    'doctor' => $f->doctorProfile?->name,
                    'doctor_profile_id' => $f->doctor_profile_id,
                    'appointment_number' => $f->appointment?->appointment_number,
                    'appointment_at' => $f->appointment
                        ? $f->appointment->appointment_date?->toDateString().' '.$f->appointment->start_time
                        : null,
                    'recommended_by' => $f->recommendedBy?->name,
                    'cancelled_by' => $f->cancelledBy?->name,
                    'cancellation_reason' => $f->cancellation_reason,
                ])->all(),
            ] : null,
            'context' => [
                'vitals' => $vitals,
                'notes' => $visit->nursingNotes->map(fn ($n) => [
                    'id' => $n->id,
                    'category' => $n->category,
                    'note' => $n->note,
                    'author' => $n->author?->name,
                    'at' => $n->created_at?->toIso8601String(),
                ])->all(),
                'procedures' => $visit->nursingProcedures->map(fn ($p) => [
                    'id' => $p->id,
                    'kind' => $p->kind,
                    'summary' => $p->summary(),
                    'outcome' => $p->outcome,
                    'done_by' => $p->doneBy?->name,
                    'done_at' => $p->done_at?->toIso8601String(),
                ])->all(),
                'tasks' => $visit->nursingTasks->map(fn ($t) => [
                    'id' => $t->id,
                    'task' => $t->task,
                    'status' => $t->status,
                    'due_at' => $t->due_at?->format('H:i'),
                    'overdue' => $t->isOverdue(),
                    'completion_note' => $t->completion_note,
                    'done_by' => $t->doneBy?->name,
                ])->all(),
            ],
            // B5.6 — the vocabularies the dose composer selects from.
            'prescriptionVocab' => [
                'frequencies' => Frequency::query()->where('active', true)
                    ->forBranch(request()->user()->branch_id)
                    ->orderBy('display_order')->orderBy('name')
                    ->get(['id', 'name', 'code', 'times_per_day'])
                    ->map(fn ($f) => [
                        'id' => $f->id,
                        'label' => $f->code ?: $f->name,
                        'times_per_day' => $f->times_per_day,
                    ])->all(),
                'routes' => AdministrationRoute::query()->where('active', true)
                    ->forBranch(request()->user()->branch_id)
                    ->orderBy('display_order')->orderBy('name')
                    ->get(['id', 'name', 'code'])
                    ->map(fn ($r) => [
                        'id' => $r->id,
                        'label' => $r->name.($r->code ? " ({$r->code})" : ''),
                    ])->all(),
                'dose_units' => PrescriptionItem::DOSE_UNITS,
                'quantity_units' => PrescriptionItem::QUANTITY_UNITS,
                // A8.10/A8.11 — sig text + course-length presets; picking
                // one fills the free-text sig / integer days (the line
                // still snapshots strings, not FKs).
                'sig_templates' => \App\Models\SigTemplate::query()->where('active', true)
                    ->forBranch(request()->user()->branch_id)
                    ->orderBy('display_order')->orderBy('name')
                    ->get(['id', 'name'])
                    ->map(fn ($s) => ['id' => $s->id, 'label' => $s->name, 'text' => $s->name])->all(),
                'durations' => \App\Models\Duration::query()->where('active', true)
                    ->forBranch(request()->user()->branch_id)
                    ->orderBy('display_order')->orderBy('days')
                    ->get(['id', 'name', 'days'])
                    ->map(fn ($d) => ['id' => $d->id, 'label' => $d->name, 'days' => $d->days])->all(),
            ],
            // B5.10 — the pickers the referral-letter composer selects
            // from: specialty + reason vocabulary.
            'referralMeta' => [
                'specialties' => \App\Models\Specialty::query()->where('active', true)
                    ->orderBy('display_order')->orderBy('name')
                    ->get(['id', 'name'])
                    ->map(fn ($s) => ['id' => $s->id, 'label' => $s->name])->all(),
                'reasons' => \App\Models\ReferralReason::query()->where('active', true)
                    ->forBranch(request()->user()->branch_id)
                    ->orderBy('display_order')->orderBy('name')
                    ->get(['id', 'name'])
                    ->map(fn ($r) => ['id' => $r->id, 'label' => $r->name])->all(),
            ],
            // B5.11 — the boilerplate the certificate composer picks
            // from; the issued document copies the text out.
            'certificateMeta' => [
                'templates' => \App\Models\CertificateTemplate::query()->where('active', true)
                    ->forBranch(request()->user()->branch_id)
                    ->orderBy('display_order')->orderBy('name')
                    ->get(['id', 'name', 'cert_type', 'body_template', 'default_days'])
                    ->map(fn ($t) => [
                        'id' => $t->id,
                        'label' => $t->name,
                        'cert_type' => $t->cert_type,
                        'body_template' => $t->body_template,
                        'default_days' => $t->default_days,
                    ])->all(),
                'types' => collect(\App\Models\CertificateTemplate::TYPES)
                    ->map(fn ($t) => ['id' => $t, 'label' => ucwords(str_replace('_', ' ', $t))])->all(),
            ],
            // B5.12 — who the review can be booked with (branch-scoped
            // doctor picker for the slot booker).
            'followUpMeta' => [
                'doctors' => \App\Models\DoctorProfile::query()->where('active', true)
                    ->forBranch(request()->user()->branch_id)
                    ->with('specialty:id,name')
                    ->orderBy('name')
                    ->get(['id', 'name', 'specialty_id'])
                    ->map(fn ($d) => [
                        'id' => $d->id,
                        'label' => $d->name.($d->specialty ? " — {$d->specialty->name}" : ''),
                    ])->all(),
            ],
        ]);
    }

    /** The doctor's exit — stamps encounter.ended_at and moves the
     *  visit to completed. From here the chart renders read-only
     *  (D-7/D-9) and every B5.x writer refuses. */
    public function finish(Visit $visit, Request $request, ConsultationService $service): RedirectResponse
    {
        // Bindings resolve pre-tenant-context — re-verify the visit
        // exists under the resolved scope (S-7).
        abort_unless(Visit::whereKey($visit->id)->exists(), 404);

        try {
            $service->endConsultation($visit, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return redirect()->route('consultations')->with('success',
            "Consultation finished — {$visit->visit_number} completed.");
    }
}
