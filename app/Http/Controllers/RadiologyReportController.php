<?php

namespace App\Http\Controllers;

use App\Models\ImagingOrderItem;
use App\Models\ImagingReport;
use App\Services\AuditLogger;
use App\Services\ImagingReportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B7.2/B7.3 — the radiology desk verbs: the desk books and runs
 *  studies (schedule/unschedule/perform), the radiologist dictates
 *  (draft → submit), the approver signs or bounces (Z-4 SoD), and
 *  corrections version through amend (C-5). Bindings resolve
 *  pre-tenant-context — re-verified on every verb (S-7/Z-1). */
class RadiologyReportController extends Controller
{
    public function schedule(ImagingOrderItem $item, Request $request, ImagingReportService $service): RedirectResponse
    {
        abort_unless(ImagingOrderItem::whereKey($item->id)->exists(), 404);
        $data = $request->validate([
            'scheduled_for' => ['required', 'string', 'max:60'],
            'room_id' => ['nullable', 'integer',
                \Illuminate\Validation\Rule::exists('imaging_rooms', 'id')
                    ->where('company_id', $request->user()->company_id)],
        ]);

        try {
            $service->schedule($item, $data['scheduled_for'], $request->user(),
                isset($data['room_id']) ? (int) $data['room_id'] : null);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Slot booked for {$item->test?->name}.");
    }

    public function unschedule(ImagingOrderItem $item, Request $request, ImagingReportService $service): RedirectResponse
    {
        abort_unless(ImagingOrderItem::whereKey($item->id)->exists(), 404);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:300']]);

        try {
            $service->unschedule($item, $request->user(), $data['reason'] ?? null);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Slot dropped — the study is back on the unscheduled lane.');
    }

    public function perform(ImagingOrderItem $item, Request $request, ImagingReportService $service): RedirectResponse
    {
        abort_unless(ImagingOrderItem::whereKey($item->id)->exists(), 404);
        $data = $request->validate(['perform_note' => ['nullable', 'string', 'max:300']]);

        try {
            $service->perform($item, $data['perform_note'] ?? null, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Performed {$item->test?->name} — ready for dictation.");
    }

    /** The contrast pre-checklist (phase-2): three gates — allergy,
     *  renal function, consent — before a contrast study performs. */
    public function checklist(ImagingOrderItem $item, Request $request, ImagingReportService $service): RedirectResponse
    {
        abort_unless(ImagingOrderItem::whereKey($item->id)->exists(), 404);
        $data = $request->validate([
            'contrast_agent_id' => ['nullable', 'integer',
                Rule::exists('contrast_agents', 'id')->where('company_id', $request->user()->company_id)->where('active', true)],
            'dose' => ['nullable', 'string', 'max:60'],
            'allergy_checked' => ['boolean'],
            'renal_function_checked' => ['boolean'],
            'consent_obtained' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $service->completeChecklist($item, $data, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Contrast pre-checklist saved.');
    }

    /** Manual PACS link — B7.4's other half when the PACS node isn't
     *  wired to push (the `pacs` integration endpoint is the other
     *  path). Relinking overwrites with the old values audited. */
    public function linkPacs(ImagingOrderItem $item, Request $request, ImagingReportService $service): RedirectResponse
    {
        abort_unless(ImagingOrderItem::whereKey($item->id)->exists(), 404);
        $data = $request->validate([
            'study_uid' => ['required', 'string', 'max:128'],
            'pacs_url' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $service->linkPacs($item, $data['study_uid'], $data['pacs_url'] ?? null,
                $request->user(), 'manual link');
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'PACS study linked.');
    }

    /** The dictation/approval page — the draft editor for the
     *  dictator, the read + sign view for the approver. */
    public function report(ImagingOrderItem $item, Request $request): Response|RedirectResponse
    {
        abort_unless(ImagingOrderItem::whereKey($item->id)->exists(), 404);
        if (! in_array($item->status, ['performed', 'reported', 'approved'], true)) {
            return redirect()->route('radiology.worklist')
                ->withErrors(['item' => "This study is {$item->status} — nothing to report yet."]);
        }

        AuditLogger::record('view', $item, module: 'radiology', pageKey: 'B7.3',
            reason: "Report desk opened for {$item->test?->name}");

        $item->loadMissing([
            'order:id,encounter_id,ordered_by,ordered_at,status,priority,clinical_note',
            'order.orderedBy:id,name',
            'order.encounter.visit:id,visit_number,patient_id',
            'order.encounter.visit.patient:id,mrn,first_name,middle_name,last_name,dob,gender_id',
            'order.encounter.visit.patient.gender:id,name',
            'order.encounter.visit.patient.activeDrugAllergies:id,patient_id,other_allergen,allergen_id',
            'order.encounter.visit.patient.activeDrugAllergies.allergen:id,name',
            'test:id,name,code,imaging_modality_id,body_region_id,uses_contrast',
            'test.modality:id,name,ionizing',
            'test.bodyRegion:id,name',
            'diagnosis:id,diagnosis_code_id,other_diagnosis',
            'diagnosis.code:id,code,name',
            'scheduledBy:id,name', 'performedBy:id,name',
            'reports' => fn ($q) => $q->orderByDesc('version')
                ->with(['reportedBy:id,name', 'approvedBy:id,name',
                    'images.uploadedBy:id,name']),
        ]);

        $o = $item->order;
        $p = $o?->encounter?->visit?->patient;
        $current = $item->currentReport();

        return Inertia::render('Radiology/ReportForm', [
            'item' => [
                'id' => $item->id,
                'status' => $item->status,
                'order_id' => $o?->id,
                'priority' => $o?->priority,
                'clinical_note' => $o?->clinical_note,
                'study' => $item->test?->name,
                'code' => $item->test?->code,
                'modality' => $item->test?->modality?->name,
                'ionizing' => (bool) $item->test?->modality?->ionizing,
                'region' => $item->test?->bodyRegion?->name,
                'side' => $item->side,
                'uses_contrast' => (bool) $item->test?->uses_contrast,
                'contrast_flag' => (bool) $item->contrast_flag,
                'pregnancy_flag' => (bool) $item->pregnancy_flag,
                'indication' => $item->diagnosis?->label(),
                'patient' => $p ? [
                    'name' => $p->fullName(), 'mrn' => $p->mrn,
                    'sex' => $p->gender?->name, 'age' => $p->ageLabel(),
                    'allergies' => $p->activeDrugAllergies
                        ->map(fn ($a) => $a->allergen?->name ?? $a->other_allergen)
                        ->filter()->values()->all(),
                ] : null,
                'visit_number' => $o?->encounter?->visit?->visit_number,
                'ordered_by' => $o?->orderedBy?->name,
                'ordered_at' => $o?->ordered_at?->format('d/m/Y H:i'),
                'scheduled_for' => $item->scheduled_for?->format('d/m/Y H:i'),
                'scheduled_by' => $item->scheduledBy?->name,
                'performed_by' => $item->performedBy?->name,
                'performed_at' => $item->performed_at?->format('d/m/Y H:i'),
                'perform_note' => $item->perform_note,
                'pacs_study_uid' => $item->pacs_study_uid,
                'pacs_url' => $item->pacs_url,
            ],
            'report' => $current ? [
                'id' => $current->id,
                'version' => $current->version,
                'status' => $current->status,
                'technique' => $current->technique,
                'findings' => $current->findings,
                'impression' => $current->impression,
                'notes' => $current->notes,
                'reported_by' => $current->reported_by,
                'reported_by_name' => $current->reportedBy?->name,
                'reported_at' => $current->reported_at?->format('d/m/Y H:i'),
                'approved' => $current->isApproved(),
                'approved_by' => $current->approvedBy?->name,
                'approved_at' => $current->approved_at?->format('d/m/Y H:i'),
                'rejected_reason' => $current->rejected_reason,
                'images' => $current->images->map(fn ($im) => [
                    'id' => $im->id,
                    'name' => $im->original_name,
                    'size_kb' => $im->size_bytes ? (int) ceil($im->size_bytes / 1024) : null,
                    'uploaded_by' => $im->uploadedBy?->name,
                    'uploaded_at' => $im->created_at?->format('d/m/Y H:i'),
                ])->all(),
            ] : null,
            // C-5 — the version rail shows the whole chain.
            'versions' => $item->reports->map(fn ($r) => [
                'id' => $r->id,
                'version' => $r->version,
                'status' => $r->status,
                'reported_by' => $r->reportedBy?->name,
                'reported_at' => $r->reported_at?->format('d/m/Y H:i'),
                'approved_at' => $r->approved_at?->format('d/m/Y H:i'),
                'amendment_reason' => $r->amendment_reason,
            ])->all(),
            // A7.4 — dictation boilerplate: the branch's active
            // templates for this modality (plus the generic set).
            'templates' => \App\Models\ImagingReportTemplate::forBranch($item->branch_id)
                ->forModality($item->test?->imaging_modality_id)
                ->where('active', true)
                ->orderBy('display_order')->orderBy('name')
                ->get(['id', 'name', 'technique_template', 'findings_template', 'impression_template'])
                ->map(fn ($t) => [
                    'id' => $t->id,
                    'name' => $t->name,
                    'technique' => $t->technique_template,
                    'findings' => $t->findings_template,
                    'impression' => $t->impression_template,
                ])->all(),
        ]);
    }

    public function storeReport(ImagingOrderItem $item, Request $request, ImagingReportService $service): RedirectResponse
    {
        abort_unless(ImagingOrderItem::whereKey($item->id)->exists(), 404);
        $data = $request->validate([
            'technique' => ['nullable', 'string', 'max:10000'],
            'findings' => ['nullable', 'string', 'max:10000'],
            'impression' => ['nullable', 'string', 'max:10000'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $service->enter($item, $data, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Draft saved.');
    }

    public function finalize(ImagingReport $report, Request $request, ImagingReportService $service): RedirectResponse
    {
        abort_unless(ImagingReport::whereKey($report->id)->exists(), 404);

        try {
            $service->finalize($report, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Report v{$report->version} submitted for approval.");
    }

    public function approve(ImagingReport $report, Request $request, ImagingReportService $service): RedirectResponse
    {
        abort_unless(ImagingReport::whereKey($report->id)->exists(), 404);

        try {
            $service->approve($report, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Report v{$report->version} approved — visible on the chart.");
    }

    public function reject(ImagingReport $report, Request $request, ImagingReportService $service): RedirectResponse
    {
        abort_unless(ImagingReport::whereKey($report->id)->exists(), 404);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300']]);

        try {
            $service->reject($report, $data['reason'], $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Report bounced back to dictation.');
    }

    public function amend(ImagingReport $report, Request $request, ImagingReportService $service): RedirectResponse
    {
        abort_unless(ImagingReport::whereKey($report->id)->exists(), 404);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300']]);

        try {
            $new = $service->amend($report, $data['reason'], $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return redirect()->route('radiology.items.report', $new->imaging_order_item_id)
            ->with('success', "Amendment v{$new->version} drafted — correct it and resubmit.");
    }
}
