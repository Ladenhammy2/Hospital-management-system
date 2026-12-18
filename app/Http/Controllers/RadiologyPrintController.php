<?php

namespace App\Http\Controllers;

use App\Models\ImagingReport;
use App\Services\AuditLogger;
use Inertia\Inertia;
use Inertia\Response;

class RadiologyPrintController extends Controller
{
    /** B7.5 — the printable report sheet. Only signed versions print:
     *  `approved_at` is the visibility gate (chart read-back uses the
     *  same rule), so a draft or an unapproved final never renders as
     *  an official document. A superseded version still prints, but the
     *  page carries its AMENDED banner (C-5). */
    public function show(ImagingReport $report): Response
    {
        // Binding resolves pre-tenant-context — re-verify under scope (S-7).
        abort_unless(ImagingReport::whereKey($report->id)->exists(), 404);
        abort_unless($report->isApproved(), 404);

        $report->loadMissing([
            'orderItem:id,imaging_order_id,imaging_test_id,side,contrast_flag,pregnancy_flag,diagnosis_id,scheduled_for,scheduled_by,performed_by,performed_at',
            'orderItem.test:id,name,code,imaging_modality_id,body_region_id,uses_contrast',
            'orderItem.test.modality:id,name',
            'orderItem.test.bodyRegion:id,name',
            'orderItem.diagnosis:id,diagnosis_code_id,other_diagnosis',
            'orderItem.diagnosis.code:id,code,name',
            'orderItem.scheduledBy:id,name', 'orderItem.performedBy:id,name',
            'orderItem.order:id,encounter_id,ordered_by,ordered_at,priority,clinical_note',
            'orderItem.order.orderedBy:id,name',
            'orderItem.order.encounter.visit:id,visit_number,patient_id',
            'orderItem.order.encounter.visit.patient:id,mrn,first_name,middle_name,last_name,dob,gender_id',
            'orderItem.order.encounter.visit.patient.gender:id,name',
            'reportedBy:id,name', 'approvedBy:id,name',
            'images:id,imaging_report_id,original_name',
            'amends:id,version',
        ]);

        $item = $report->orderItem;
        $o = $item?->order;
        $p = $o?->encounter?->visit?->patient;

        // The version that supersedes this one, if any (for the banner).
        $supersededBy = $item?->reports()
            ->where('version', '>', $report->version)
            ->orderBy('version')->first();

        AuditLogger::record('view', $report, module: 'radiology', pageKey: 'B7.5',
            reason: "Report v{$report->version} printed");

        return Inertia::render('Radiology/PrintReport', [
            'report' => [
                'id' => $report->id,
                'version' => $report->version,
                'status' => $report->status,
                'technique' => $report->technique,
                'findings' => $report->findings,
                'impression' => $report->impression,
                'notes' => $report->notes,
                'reported_by' => $report->reportedBy?->name,
                'reported_at' => $report->reported_at?->format('d/m/Y H:i'),
                'approved_by' => $report->approvedBy?->name,
                'approved_at' => $report->approved_at?->format('d/m/Y H:i'),
                // C-5 banners — both directions of the chain.
                'amends_version' => $report->amends?->version,
                'amendment_reason' => $report->amendment_reason,
                'superseded_by_version' => $supersededBy?->version,
                'image_count' => $report->images->count(),
                'image_names' => $report->images->pluck('original_name')->all(),
            ],
            'study' => [
                'name' => $item?->test?->name,
                'code' => $item?->test?->code,
                'modality' => $item?->test?->modality?->name,
                'region' => $item?->test?->bodyRegion?->name,
                'side' => $item?->side,
                'uses_contrast' => (bool) $item?->test?->uses_contrast,
                'indication' => $item?->diagnosis?->label(),
                'priority' => $o?->priority,
                'clinical_note' => $o?->clinical_note,
            ],
            // C-9 — every hand that touched the study, stamped.
            'stamps' => [
                'ordered_by' => $o?->orderedBy?->name,
                'ordered_at' => $o?->ordered_at?->format('d/m/Y H:i'),
                'scheduled_for' => $item?->scheduled_for?->format('d/m/Y H:i'),
                'performed_by' => $item?->performedBy?->name,
                'performed_at' => $item?->performed_at?->format('d/m/Y H:i'),
            ],
            'patient' => $p ? [
                'name' => $p->fullName(),
                'mrn' => $p->mrn,
                'sex' => $p->gender?->name,
                'age' => $p->ageLabel(),
            ] : null,
            'visit_number' => $o?->encounter?->visit?->visit_number,
        ]);
    }
}
