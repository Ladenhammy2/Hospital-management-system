<?php

namespace App\Http\Controllers;

use App\Models\LabOrderItem;
use App\Models\LabReferral;
use App\Services\AuditLogger;
use App\Services\LabReferralService;
use App\Support\RestrictedLab;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B6.11 — Referral Lab Tracking: samples sent to outside
 *  laboratories. Three lanes: items sendable now (`received` at the
 *  bench), live send-outs (with overdue flags on expected-back), and
 *  the returned/cancelled history. Restricted items stay masked
 *  (S-9). */
class LabReferralController extends Controller
{
    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'laboratory', pageKey: 'B6.11',
            reason: 'Referral tracker viewed');

        $user = $request->user();
        $itemPayload = function (LabOrderItem $i) use ($user) {
            $o = $i->order;
            $p = $o?->encounter?->visit?->patient;

            return [
                'id' => $i->id,
                'test' => RestrictedLab::testName($i->test, $user, $i),
                'restricted' => (bool) $i->test?->restricted,
                'accession' => $i->latestSample()?->accession_number,
                'visit_number' => $o?->encounter?->visit?->visit_number,
                'priority' => $o?->priority,
                'patient' => $p ? ['name' => $p->fullName(), 'mrn' => $p->mrn] : null,
            ];
        };

        // Items on the bench with no live send-out — the sendable lane.
        $sendable = LabOrderItem::query()
            ->where('status', 'received')
            ->whereDoesntHave('referrals', fn ($q) => $q->where('status', 'sent'))
            ->with(['test:id,name,restricted',
                'order:id,encounter_id,ordered_by,priority',
                'order.encounter.visit:id,visit_number,patient_id',
                'order.encounter.visit.patient:id,mrn,first_name,middle_name,last_name',
                'order.encounter.doctorProfile:id,staff_id',
                'order.encounter.doctorProfile.staff:id,user_id',
                'samples:id,accession_number,collected_by,received_by',
                'results:id,lab_order_item_id,status,entered_by,validated_by,released_by,released_at'])
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map($itemPayload)->all();

        $row = function (LabReferral $r) use ($user, $itemPayload) {
            return [
                'id' => $r->id,
                'status' => $r->status,
                'referred_to' => $r->referred_to,
                'reference' => $r->reference,
                'sent_by' => $r->sentBy?->name,
                'sent_at' => $r->sent_at?->format('d/m/Y H:i'),
                'expected_back_on' => $r->expected_back_on?->format('d/m/Y'),
                'overdue' => $r->isOverdue(),
                'received_by' => $r->receivedBy?->name,
                'received_at' => $r->received_at?->format('d/m/Y H:i'),
                'result_summary' => $r->result_summary,
                'cancelled_reason' => $r->cancelled_reason,
                'notes' => $r->notes,
                'item' => $r->item ? $itemPayload($r->item) : null,
            ];
        };

        $with = [
            'item.test:id,name,restricted',
            'item.order:id,encounter_id,ordered_by,priority',
            'item.order.encounter.visit:id,visit_number,patient_id',
            'item.order.encounter.visit.patient:id,mrn,first_name,middle_name,last_name',
            'item.order.encounter.doctorProfile:id,staff_id',
            'item.order.encounter.doctorProfile.staff:id,user_id',
            'item.samples:id,accession_number,collected_by,received_by',
            'item.results:id,lab_order_item_id,status,entered_by,validated_by,released_by,released_at',
            'sentBy:id,name', 'receivedBy:id,name',
        ];

        $live = LabReferral::query()->where('status', 'sent')->with($with)
            ->orderBy('sent_at')->get()->map($row)->all();

        // History takes an optional send-out window; no dates = the
        // latest 50, unchanged. The bench and live lanes are current
        // state — a range never filters them.
        $from = $request->date('from')?->toDateString();
        $to = $request->date('to')?->toDateString();
        if ($from && $to && $to < $from) {
            [$from, $to] = [$to, $from];
        }

        $history = LabReferral::query()->whereIn('status', ['received', 'cancelled'])->with($with)
            ->when($from, fn ($q) => $q->whereDate('sent_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('sent_at', '<=', $to))
            ->orderByDesc('id')->limit($from || $to ? 200 : 50)->get()->map($row)->all();

        return Inertia::render('Laboratory/Referrals', [
            'sendable' => $sendable,
            'live' => $live,
            'history' => $history,
            'stats' => [
                'out' => count($live),
                'overdue' => collect($live)->where('overdue', true)->count(),
                'back_today' => LabReferral::query()->where('status', 'received')
                    ->whereDate('received_at', now()->toDateString())->count(),
            ],
            'filters' => ['from' => $from, 'to' => $to],
            // A6.18 — the send dialog's master pick; the free-text
            // field stays as the one-off fallback.
            'externalLabOptions' => \App\Models\ExternalLab::query()->where('active', true)
                ->forBranch($request->user()->branch_id)
                ->orderBy('name')->get(['id', 'name', 'phone']),
        ]);
    }

    public function send(Request $request, LabReferralService $service): RedirectResponse
    {
        $company = $request->user()->company_id;
        $data = $request->validate([
            'lab_order_item_id' => ['required', 'integer',
                Rule::exists('lab_order_items', 'id')->where('company_id', $company)],
            'external_lab_id' => ['nullable', 'integer',
                Rule::exists('external_labs', 'id')->where('company_id', $company)->where('active', true)],
            'referred_to' => ['required_without:external_lab_id', 'nullable', 'string', 'max:150'],
            'reference' => ['nullable', 'string', 'max:80'],
            'expected_back_on' => ['nullable', 'date', 'after_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $item = LabOrderItem::find($data['lab_order_item_id']);

        try {
            $referral = $service->send($item, $data, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Sent out to {$referral->referred_to} — tracking until it comes back.");
    }

    public function receive(LabReferral $referral, Request $request, LabReferralService $service): RedirectResponse
    {
        abort_unless(LabReferral::whereKey($referral->id)->exists(), 404);

        $data = $request->validate([
            'result_summary' => ['required', 'string', 'max:1000'],
        ]);

        try {
            $service->markReceived($referral, $data['result_summary'], $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Referral result logged — key it in Result Entry.');
    }

    public function cancel(LabReferral $referral, Request $request, LabReferralService $service): RedirectResponse
    {
        abort_unless(LabReferral::whereKey($referral->id)->exists(), 404);

        $data = $request->validate(['reason' => ['required', 'string', 'max:300']]);

        try {
            $service->cancel($referral, $data['reason'], $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Send-out cancelled.');
    }
}
