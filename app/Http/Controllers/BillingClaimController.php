<?php

namespace App\Http\Controllers;

use App\Models\InsuranceClaim;
use App\Models\Invoice;
use App\Services\ChargeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B9.4 — insurance claim preparation. A claim is the paper an
 *  insurer settles: prepared from a sponsor-billed invoice (B9.5),
 *  `CLM-` numbered (F-9), draft → submitted. B11 builds tracking,
 *  remittance and resubmission on top. */
class BillingClaimController extends Controller
{
    public function index(Request $request): Response
    {
        $status = $request->string('status')->toString() ?: 'all';
        $q = trim($request->string('q')->toString());

        $rows = InsuranceClaim::with([
            'invoice:id,invoice_number,patient_id,total,status',
            'invoice.patient:id,mrn,first_name,middle_name,last_name',
            'sponsor:id,name', 'preparedBy:id,name', 'submittedBy:id,name',
        ])
            ->when($status !== 'all', fn ($s) => $s->where('status', $status))
            ->when($q !== '', fn ($s) => $s->where(fn ($w) => $w
                ->where('claim_number', 'like', "%{$q}%")
                ->orWhereHas('sponsor', fn ($x) => $x->where('name', 'like', "%{$q}%"))
                ->orWhereHas('invoice', fn ($x) => $x->where('invoice_number', 'like', "%{$q}%"))
            ))
            ->orderByDesc('id')->limit(300)->get()
            ->map(fn (InsuranceClaim $c) => [
                'id' => $c->id,
                'number' => $c->claim_number,
                'invoice_id' => $c->invoice_id,
                'invoice' => $c->invoice?->invoice_number,
                'patient' => $c->invoice?->patient?->fullName(),
                'mrn' => $c->invoice?->patient?->mrn,
                'sponsor' => $c->sponsor?->name,
                'amount' => (float) $c->amount,
                'invoice_total' => (float) ($c->invoice?->total ?? 0),
                'status' => $c->status,
                'prepared_by' => $c->preparedBy?->name,
                'submitted_by' => $c->submittedBy?->name,
                'submitted_at' => $c->submitted_at?->toDateTimeString(),
                'created_at' => $c->created_at?->toDateTimeString(),
            ]);

        return Inertia::render('Billing/Claims', [
            'rows' => $rows,
            'filters' => ['status' => $status, 'q' => $q],
            'stats' => [
                'drafts' => InsuranceClaim::where('status', 'draft')->count(),
                'submitted' => InsuranceClaim::where('status', 'submitted')->count(),
                'submitted_value' => (float) InsuranceClaim::where('status', 'submitted')->sum('amount'),
            ],
        ]);
    }

    /** Prepare the claim shell on a sponsor-billed invoice. */
    public function store(Request $request, Invoice $invoice, ChargeService $charges): RedirectResponse
    {
        abort_unless(Invoice::whereKey($invoice->id)->exists(), 404);
        $data = $request->validate(['notes' => ['nullable', 'string', 'max:500']]);

        try {
            $charges->prepareClaim($invoice, $data['notes'] ?? null, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Claim prepared — review and submit it.');
    }

    public function submit(Request $request, InsuranceClaim $claim, ChargeService $charges): RedirectResponse
    {
        abort_unless(InsuranceClaim::whereKey($claim->id)->exists(), 404);

        try {
            $charges->submitClaim($claim, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Claim {$claim->fresh()->claim_number} submitted.");
    }
}
