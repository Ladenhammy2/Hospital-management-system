<?php

namespace App\Http\Controllers;

use App\Models\LabOrder;
use App\Models\LabSample;
use App\Services\AuditLogger;
use App\Services\LabSampleService;
use App\Support\RestrictedLab;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B6.2–B6.4 — the bench's write endpoints. Every entry re-verifies
 *  the bound row under the resolved tenant scope (S-7) and hands the
 *  lifecycle rules to LabSampleService — the controller stays thin. */
class LabSampleController extends Controller
{
    /** B6.2 — draw a tube covering the picked order items. */
    public function collect(LabOrder $order, Request $request, LabSampleService $service): RedirectResponse
    {
        abort_unless(LabOrder::whereKey($order->id)->exists(), 404);

        $company = $request->user()->company_id;
        $data = $request->validate([
            'item_ids' => ['required', 'array', 'min:1', 'max:30'],
            'item_ids.*' => ['integer', Rule::exists('lab_order_items', 'id')->where('company_id', $company)],
            'collection_method_id' => ['nullable', 'integer',
                Rule::exists('collection_methods', 'id')->where('company_id', $company)->where('active', true)],
            'container_id' => ['nullable', 'integer',
                Rule::exists('specimen_containers', 'id')->where('company_id', $company)->where('active', true)],
        ]);

        try {
            $sample = $service->collect($order, $data['item_ids'], $request->user(), $data);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success',
            "{$sample->accession_number} collected — {$sample->items->count()} test(s) on the tube. Print the label.");
    }

    /** B6.3 — accession-scan receive (the barcode path): the number on
     *  the tube is the lookup; a foreign or stale accession is a 404,
     *  a non-collected one is a validation error. */
    public function receiveByAccession(Request $request, LabSampleService $service): RedirectResponse
    {
        $data = $request->validate([
            'accession_number' => ['required', 'string', 'max:20'],
        ]);

        $sample = LabSample::where('accession_number', trim($data['accession_number']))->first();
        abort_unless($sample, 404);

        try {
            $service->receive($sample, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "{$sample->accession_number} received at the bench.");
    }

    /** B6.3 — the row-button receive. */
    public function receive(LabSample $sample, Request $request, LabSampleService $service): RedirectResponse
    {
        $this->abortIfOffBench($sample);

        try {
            $service->receive($sample, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "{$sample->accession_number} received at the bench.");
    }

    /** B6.4 — refuse the tube: reason mandatory, items go back for a
     *  fresh draw. */
    public function reject(LabSample $sample, Request $request, LabSampleService $service): RedirectResponse
    {
        $this->abortIfOffBench($sample);

        $company = $request->user()->company_id;
        $data = $request->validate([
            'rejection_reason_id' => ['required', 'integer',
                Rule::exists('rejection_reasons', 'id')->where('company_id', $company)->where('active', true)],
            'note' => ['nullable', 'string', 'max:300'],
        ]);

        try {
            $service->reject($sample, $data['rejection_reason_id'], $data['note'] ?? null, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success',
            "{$sample->accession_number} rejected — its tests are back on the draw list.");
    }

    /** B6.2 — the printable tube label: accession + two patient
     *  identifiers + the tube to pick (C-1). */
    public function label(LabSample $sample, Request $request): Response
    {
        $this->abortIfOffBench($sample);

        AuditLogger::record('view', $sample, module: 'laboratory', pageKey: 'B6.2',
            reason: "Label printed for {$sample->accession_number}");

        // S-12 — restricted test names never print for non-B6.R
        // viewers; the tube still labels (accession + patient IDs).

        $sample->loadMissing([
            'items.test:id,name,code,restricted',
            'items.results:id,lab_order_item_id,status,entered_by,validated_by,released_by,released_at',
            'specimenType:id,name', 'container:id,name,colour',
            'collectionMethod:id,name', 'collectedBy:id,name',
            'order.encounter.visit:id,visit_number,patient_id',
            'order.encounter.visit.patient:id,mrn,first_name,middle_name,last_name,dob,gender_id',
            'order.encounter.visit.patient.gender:id,name',
            'order.encounter.doctorProfile:id,staff_id',
            'order.encounter.doctorProfile.staff:id,user_id',
            'order.orderedBy:id,name',
        ]);

        $patient = $sample->order?->encounter?->visit?->patient;

        return Inertia::render('Laboratory/SampleLabel', [
            'sample' => [
                'accession_number' => $sample->accession_number,
                'status' => $sample->status,
                'specimen' => $sample->specimenType?->name,
                'container' => $sample->container?->name,
                'container_colour' => $sample->container?->colour,
                'method' => $sample->collectionMethod?->name,
                'collected_by' => $sample->collectedBy?->name,
                'collected_at' => $sample->collected_at?->toIso8601String(),
                'tests' => $sample->items->map(fn ($i) => [
                    'name' => RestrictedLab::testName(
                        $i->test, $request->user(), $i->setRelation('order', $sample->order)),
                    'code' => $i->test?->restricted
                        && ! RestrictedLab::sees($i->test, $request->user(), $i)
                        ? null : $i->test?->code,
                ])->values()->all(),
                'ordered_by' => $sample->order?->orderedBy?->name,
                'priority' => $sample->order?->priority,
            ],
            'patient' => $patient ? [
                'name' => $patient->fullName(),
                'mrn' => $patient->mrn,
                'dob' => $patient->dob?->format('d/m/Y'),
                'sex' => $patient->gender?->name,
            ] : null,
            'visit_number' => $sample->order?->encounter?->visit?->visit_number,
        ]);
    }

    /** Tenant + bench re-verify — bindings resolve before the tenant
     *  context middleware (S-7). */
    protected function abortIfOffBench(LabSample $sample): void
    {
        abort_unless(LabSample::whereKey($sample->id)->exists(), 404);
    }
}
