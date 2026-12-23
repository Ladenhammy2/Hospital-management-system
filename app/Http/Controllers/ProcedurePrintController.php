<?php

namespace App\Http\Controllers;

use App\Models\ProcedureOrderItem;
use App\Models\ProcedureRecord;
use App\Services\AuditLogger;
use App\Services\ProcedureConsumableService;
use Inertia\Inertia;
use Inertia\Response;

class ProcedurePrintController extends Controller
{
    /** B4.9 — the printable procedure sheet: the performed line's
     *  operational document (order + scheduling + performance + consent
     *  + materials + the document pipeline's position). Unlike the
     *  record print it needs no signed document — it exists precisely
     *  for lines that stay `done` forever, so the gate is the performed
     *  set, not approval. */
    public function sheet(ProcedureOrderItem $item, ProcedureConsumableService $consumables): Response
    {
        // Binding resolves pre-tenant-context — re-verify under scope (S-7).
        abort_unless(ProcedureOrderItem::whereKey($item->id)->exists(), 404);
        abort_unless(in_array($item->status, ProcedureOrderItem::DONE_SET, true), 404);

        $item->loadMissing([
            'procedure:id,name,code,category',
            'diagnosis:id,diagnosis_code_id,other_diagnosis',
            'diagnosis.code:id,code,name',
            'room:id,name',
            'scheduledBy:id,name', 'performedBy:id,name',
            'order:id,encounter_id,ordered_by,ordered_at,priority,clinical_note,buyer_name,buyer_age,buyer_gender_id',
            'order.orderedBy:id,name',
            'order.buyerGender:id,name',
            'order.encounter.visit:id,visit_number,patient_id',
            'order.encounter.visit.patient:id,mrn,first_name,middle_name,last_name,dob,gender_id',
            'order.encounter.visit.patient.gender:id,name',
        ]);

        $o = $item->order;
        $p = $o?->encounter?->visit?->patient;

        // Pipeline position per required document — body never leaks here;
        // the sheet shows sign-off state, not record content.
        $documents = collect($item->requiredDocTypes())->map(function ($t) use ($item) {
            $r = $item->currentRecord($t);

            return [
                'doc_type' => $t,
                'version' => $r?->version,
                'status' => $r?->status,
                'approved' => (bool) $r?->isApproved(),
            ];
        })->all();

        AuditLogger::record('view', $item, module: 'procedures', pageKey: 'B4.9',
            reason: "procedure sheet printed (status {$item->status})");

        return Inertia::render('Procedures/PrintSheet', [
            'item' => [
                'id' => $item->id,
                'status' => $item->status,
                'perform_note' => $item->perform_note,
                'started_at' => $item->started_at?->format('d/m/Y H:i'),
            ],
            'documents' => $documents,
            'materials' => $consumables->usageFor($item),
            'procedure' => [
                'name' => $item->procedure?->name,
                'code' => $item->procedure?->code,
                'category' => $item->procedure?->category,
                'site' => $item->site,
                'anesthesia' => $item->anesthesia,
                'indication' => $item->diagnosis?->label(),
                'room' => $item->room?->name,
                'scheduled_for' => $item->scheduled_for?->format('d/m/Y H:i'),
                'performed_by' => $item->performedBy?->name,
                'performed_at' => $item->performed_at?->format('d/m/Y H:i'),
                'consent_obtained' => (bool) $item->consent_obtained,
                'consent_note' => $item->consent_note,
                'consent_docs' => $item->consentDocuments()->count(),
            ],
            'order' => [
                'id' => $o?->id,
                'visit_number' => $o?->encounter?->visit?->visit_number,
                'ordered_by' => $o?->orderedBy?->name,
                'ordered_at' => $o?->ordered_at?->format('d/m/Y H:i'),
                'priority' => $o?->priority,
                'clinical_note' => $o?->clinical_note,
            ],
            'patient' => $p ? [
                'name' => $p->fullName(), 'mrn' => $p->mrn,
                'sex' => $p->gender?->name, 'age' => $p->ageLabel(),
            ] : ($o?->buyer_name ? [
                'name' => $o->buyer_name, 'mrn' => null, 'walkin' => true,
                'sex' => $o->buyerGender?->name,
                'age' => $o->buyer_age !== null ? "{$o->buyer_age}y" : null,
            ] : null),
        ]);
    }

    /** B4.9 — the printable operative document. Only signed versions
     *  print: `approved_at` is the visibility gate (chart read-back
     *  uses the same rule), so a draft or an unapproved final never
     *  renders as an official document. A superseded version still
     *  prints, but the page carries its AMENDED banner (C-5). */
    public function show(ProcedureRecord $record): Response
    {
        // Binding resolves pre-tenant-context — re-verify under scope (S-7).
        abort_unless(ProcedureRecord::whereKey($record->id)->exists(), 404);
        abort_unless($record->isApproved(), 404);

        $record->loadMissing([
            'orderItem:id,procedure_order_id,procedure_id,site,anesthesia,status,diagnosis_id,room_id,scheduled_for,scheduled_by,started_at,performed_by,performed_at,perform_note,consent_obtained,consent_note',
            'orderItem.procedure:id,name,code,category',
            'orderItem.diagnosis:id,diagnosis_code_id,other_diagnosis',
            'orderItem.diagnosis.code:id,code,name',
            'orderItem.room:id,name',
            'orderItem.scheduledBy:id,name', 'orderItem.performedBy:id,name',
            'orderItem.order:id,encounter_id,ordered_by,ordered_at,priority,clinical_note,buyer_name,buyer_age,buyer_gender_id',
            'orderItem.order.orderedBy:id,name',
            'orderItem.order.buyerGender:id,name',
            'orderItem.order.encounter.visit:id,visit_number,patient_id',
            'orderItem.order.encounter.visit.patient:id,mrn,first_name,middle_name,last_name,dob,gender_id',
            'orderItem.order.encounter.visit.patient.gender:id,name',
            'reportedBy:id,name', 'approvedBy:id,name',
            'amends:id,version',
        ]);

        $item = $record->orderItem;
        $o = $item?->order;
        $p = $o?->encounter?->visit?->patient;

        // The version that supersedes this one, if any (for the banner).
        $supersededBy = $item?->records()
            ->where('doc_type', $record->doc_type)
            ->where('version', '>', $record->version)
            ->orderBy('version')->first();

        AuditLogger::record('view', $record, module: 'procedures', pageKey: 'B4.9',
            reason: "{$record->doc_type} v{$record->version} printed");

        return Inertia::render('Procedures/PrintRecord', [
            'record' => [
                'id' => $record->id,
                'doc_type' => $record->doc_type,
                'version' => $record->version,
                'status' => $record->status,
                'technique' => $record->technique,
                'findings' => $record->findings,
                'outcome' => $record->outcome,
                'complications' => $record->complications,
                'notes' => $record->notes,
                'reported_by' => $record->reportedBy?->name,
                'reported_at' => $record->reported_at?->format('d/m/Y H:i'),
                'approved_by' => $record->approvedBy?->name,
                'approved_at' => $record->approved_at?->format('d/m/Y H:i'),
                // C-5 banners — both directions of the chain.
                'amends_version' => $record->amends?->version,
                'amendment_reason' => $record->amendment_reason,
                'superseded_by_version' => $supersededBy?->version,
            ],
            'procedure' => [
                'name' => $item?->procedure?->name,
                'code' => $item?->procedure?->code,
                'category' => $item?->procedure?->category,
                'site' => $item?->site,
                'anesthesia' => $item?->anesthesia,
                'indication' => $item?->diagnosis?->label(),
                'room' => $item?->room?->name,
                'scheduled_for' => $item?->scheduled_for?->format('d/m/Y H:i'),
                'performed_by' => $item?->performedBy?->name,
                'performed_at' => $item?->performed_at?->format('d/m/Y H:i'),
                'consent_obtained' => (bool) $item?->consent_obtained,
                'consent_note' => $item?->consent_note,
                'consent_docs' => $item?->consentDocuments()->count() ?? 0,
            ],
            'order' => [
                'id' => $o?->id,
                'visit_number' => $o?->encounter?->visit?->visit_number,
                'ordered_by' => $o?->orderedBy?->name,
                'ordered_at' => $o?->ordered_at?->format('d/m/Y H:i'),
                'clinical_note' => $o?->clinical_note,
            ],
            'patient' => $p ? [
                'name' => $p->fullName(), 'mrn' => $p->mrn,
                'sex' => $p->gender?->name, 'age' => $p->ageLabel(),
            ] : ($o?->buyer_name ? [
                'name' => $o->buyer_name, 'mrn' => null, 'walkin' => true,
                'sex' => $o->buyerGender?->name,
                'age' => $o->buyer_age !== null ? "{$o->buyer_age}y" : null,
            ] : null),
        ]);
    }
}
