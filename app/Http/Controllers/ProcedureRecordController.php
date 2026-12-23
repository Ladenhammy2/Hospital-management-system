<?php

namespace App\Http\Controllers;

use App\Models\ProcedureOrderItem;
use App\Models\ProcedureRecord;
use App\Services\AuditLogger;
use App\Services\ProcedureRecordService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B4.8 — the operative-record desk: the clinician dictates the
 *  op note (and the anaesthesia chart on deep-anaesthesia lines),
 *  submits it, the approver signs or bounces (Z-4 SoD), and
 *  corrections version through amend (C-5). Bindings resolve
 *  pre-tenant-context — re-verified on every verb (S-7/Z-1). */
class ProcedureRecordController extends Controller
{
    /** The dictation/approval page — the draft editor for the
     *  dictator, the read + sign view for the approver. */
    public function record(ProcedureOrderItem $item, Request $request): Response|RedirectResponse
    {
        abort_unless(ProcedureOrderItem::whereKey($item->id)->exists(), 404);
        if (! in_array($item->status, ['done', 'documented', 'approved'], true)) {
            return redirect()->route('procedure-room.worklist')
                ->withErrors(['item' => "This procedure is {$item->status} — nothing to document yet."]);
        }

        AuditLogger::record('view', $item, module: 'procedures', pageKey: 'B4.8',
            reason: "Record desk opened for {$item->procedure?->name}");

        $item->loadMissing([
            'order:id,encounter_id,ordered_by,ordered_at,status,priority,clinical_note,buyer_name,buyer_age,buyer_gender_id',
            'order.orderedBy:id,name',
            'order.buyerGender:id,name',
            'order.encounter.visit:id,visit_number,patient_id',
            'order.encounter.visit.patient:id,mrn,first_name,middle_name,last_name,dob,gender_id',
            'order.encounter.visit.patient.gender:id,name',
            'procedure:id,name,code,category,theatre_required,consent_required,duration_minutes',
            'diagnosis:id,diagnosis_code_id,other_diagnosis',
            'diagnosis.code:id,code,name',
            'room:id,name,room_type',
            'scheduledBy:id,name', 'startedBy:id,name', 'performedBy:id,name', 'consentBy:id,name',
            'records' => fn ($q) => $q->orderBy('doc_type')->orderByDesc('version')
                ->with(['reportedBy:id,name', 'approvedBy:id,name', 'amends:id,version']),
            'consentDocuments:id,procedure_order_item_id,original_name,size_bytes,uploaded_by,created_at',
            'consentDocuments.uploadedBy:id,name',
        ]);

        $o = $item->order;
        $p = $o?->encounter?->visit?->patient;

        $serializeDoc = fn (string $doc) => ($r = $item->currentRecord($doc)) ? [
            'id' => $r->id,
            'doc_type' => $r->doc_type,
            'version' => $r->version,
            'status' => $r->status,
            'technique' => $r->technique,
            'findings' => $r->findings,
            'outcome' => $r->outcome,
            'complications' => $r->complications,
            'notes' => $r->notes,
            'reported_by' => $r->reported_by,
            'reported_by_name' => $r->reportedBy?->name,
            'reported_at' => $r->reported_at?->format('d/m/Y H:i'),
            'approved' => $r->isApproved(),
            'approved_by' => $r->approvedBy?->name,
            'approved_at' => $r->approved_at?->format('d/m/Y H:i'),
            'rejected_reason' => $r->rejected_reason,
        ] : null;

        return Inertia::render('Procedures/RecordForm', [
            'item' => [
                'id' => $item->id,
                'status' => $item->status,
                'order_id' => $o?->id,
                'priority' => $o?->priority,
                'clinical_note' => $o?->clinical_note,
                'procedure' => $item->procedure?->name,
                'code' => $item->procedure?->code,
                'category' => $item->procedure?->category,
                'site' => $item->site,
                'anesthesia' => $item->anesthesia,
                'indication' => $item->diagnosis?->label(),
                'theatre' => (bool) $item->procedure?->theatre_required,
                'consent_required' => (bool) $item->procedure?->consent_required,
                'consent_obtained' => (bool) $item->consent_obtained,
                'consent_note' => $item->consent_note,
                'consent_by' => $item->consentBy?->name,
                'room' => $item->room?->name,
                'patient' => $p ? [
                    'name' => $p->fullName(), 'mrn' => $p->mrn,
                    'sex' => $p->gender?->name, 'age' => $p->ageLabel(),
                ] : ($o?->buyer_name ? [
                    'name' => $o->buyer_name, 'mrn' => null, 'walkin' => true,
                    'sex' => $o->buyerGender?->name,
                    'age' => $o->buyer_age !== null ? "{$o->buyer_age}y" : null,
                ] : null),
                'visit_number' => $o?->encounter?->visit?->visit_number,
                'ordered_by' => $o?->orderedBy?->name,
                'ordered_at' => $o?->ordered_at?->format('d/m/Y H:i'),
                'scheduled_for' => $item->scheduled_for?->format('d/m/Y H:i'),
                'scheduled_by' => $item->scheduledBy?->name,
                'started_at' => $item->started_at?->format('d/m/Y H:i'),
                'performed_by' => $item->performedBy?->name,
                'performed_at' => $item->performed_at?->format('d/m/Y H:i'),
                'perform_note' => $item->perform_note,
            ],
            'op_note' => $serializeDoc('op_note'),
            'anaesthesia' => $serializeDoc('anaesthesia'),
            'required_docs' => $item->requiredDocTypes(),
            // C-5 — the version rail shows the whole chain per doc.
            'versions' => $item->records->map(fn (ProcedureRecord $r) => [
                'id' => $r->id,
                'doc_type' => $r->doc_type,
                'version' => $r->version,
                'status' => $r->status,
                'reported_by' => $r->reportedBy?->name,
                'reported_at' => $r->reported_at?->format('d/m/Y H:i'),
                'approved_at' => $r->approved_at?->format('d/m/Y H:i'),
                'amendment_reason' => $r->amendment_reason,
            ])->all(),
            // B4.10 — the usage receipt + what the kit expected. The
            // panel is editable while the item is `done` (corrections
            // post deltas); frozen from `documented` on.
            'materials' => app(\App\Services\ProcedureConsumableService::class)->usageFor($item),
            'kit' => $item->procedure
                ? app(\App\Services\ProcedureConsumableService::class)->kitFor($item->procedure)
                : [],
            'consumableOptions' => \App\Models\Drug::forBranch($request->user()->branch_id)
                ->where('is_consumable', true)->where('active', true)
                ->orderBy('name')->get(['id', 'name', 'strength', 'dosage_form_id'])
                ->map(fn ($d) => ['value' => $d->id, 'label' => $d->label()])->all(),
            // B4.11 — the scanned consent forms on this line.
            'consent_docs' => $item->consentDocuments->map(fn ($d) => [
                'id' => $d->id,
                'name' => $d->original_name,
                'size_kb' => (int) ceil($d->size_bytes / 1024),
                'uploaded_by' => $d->uploadedBy?->name,
                'uploaded_at' => $d->created_at?->format('d/m/Y H:i'),
            ])->all(),
        ]);
    }

    public function storeRecord(ProcedureOrderItem $item, Request $request, ProcedureRecordService $service): RedirectResponse
    {
        abort_unless(ProcedureOrderItem::whereKey($item->id)->exists(), 404);
        $data = $request->validate([
            'doc_type' => ['required', \Illuminate\Validation\Rule::in(ProcedureRecord::DOC_TYPES)],
            'technique' => ['nullable', 'string', 'max:10000'],
            'findings' => ['nullable', 'string', 'max:10000'],
            'outcome' => ['nullable', 'string', 'max:10000'],
            'complications' => ['nullable', 'string', 'max:10000'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $service->enter($item, $data['doc_type'], $data, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Draft saved.');
    }

    public function finalize(ProcedureRecord $record, Request $request, ProcedureRecordService $service): RedirectResponse
    {
        abort_unless(ProcedureRecord::whereKey($record->id)->exists(), 404);

        try {
            $service->finalize($record, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "{$record->doc_type} v{$record->version} submitted for approval.");
    }

    public function approve(ProcedureRecord $record, Request $request, ProcedureRecordService $service): RedirectResponse
    {
        abort_unless(ProcedureRecord::whereKey($record->id)->exists(), 404);

        try {
            $service->approve($record, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "{$record->doc_type} v{$record->version} approved — visible on the chart.");
    }

    public function reject(ProcedureRecord $record, Request $request, ProcedureRecordService $service): RedirectResponse
    {
        abort_unless(ProcedureRecord::whereKey($record->id)->exists(), 404);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300']]);

        try {
            $service->reject($record, $data['reason'], $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Record bounced back to dictation.');
    }

    public function amend(ProcedureRecord $record, Request $request, ProcedureRecordService $service): RedirectResponse
    {
        abort_unless(ProcedureRecord::whereKey($record->id)->exists(), 404);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300']]);

        try {
            $new = $service->amend($record, $data['reason'], $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return redirect()->route('procedure-room.items.record', $new->procedure_order_item_id)
            ->with('success', "Amendment v{$new->version} drafted — correct it and resubmit.");
    }
}
