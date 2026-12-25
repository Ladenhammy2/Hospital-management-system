<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\Patient;
use App\Models\PatientDeposit;
use App\Models\Payment;
use App\Services\ChargeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B9.11 — deposits / advances: money taken on account against a
 *  patient (not a bill yet). Collection binds the cashier's open
 *  shift (F-6), `client_ref` replays (F-5), balances derive from
 *  application legs (F-10). Applying mints a real RCP receipt on the
 *  invoice — method 'deposit' — so the paper trail is complete. */
class DepositController extends Controller
{
    public function index(Request $request): Response
    {
        $status = $request->string('status')->toString() ?: 'open';
        $q = trim($request->string('q')->toString());
        $from = $request->date('from')?->toDateString();
        $to = $request->date('to')?->toDateString();
        if ($from && $to && $to < $from) {
            [$from, $to] = [$to, $from];
        }

        $rows = PatientDeposit::with([
            'patient:id,mrn,first_name,middle_name,last_name',
            'receiver:id,name', 'reverser:id,name', 'applications',
        ])
            ->when($status === 'open', fn ($s) => $s->where('status', 'posted'))
            ->when(in_array($status, PatientDeposit::STATUSES, true), fn ($s) => $s->where('status', $status))
            ->when($q !== '', fn ($s) => $s->where(fn ($w) => $w
                ->where('deposit_number', 'like', "%{$q}%")
                ->orWhereHas('patient', fn ($p) => $p
                    ->where('mrn', 'like', "%{$q}%")
                    ->orWhere('first_name', 'like', "%{$q}%")
                    ->orWhere('last_name', 'like', "%{$q}%"))
            ))
            ->when($from, fn ($s) => $s->whereDate('received_at', '>=', $from))
            ->when($to, fn ($s) => $s->whereDate('received_at', '<=', $to))
            ->orderByDesc('id')->limit(300)->get()
            ->map(fn (PatientDeposit $d) => [
                'id' => $d->id,
                'number' => $d->deposit_number,
                'patient' => $d->patient?->fullName(),
                'mrn' => $d->patient?->mrn,
                'amount' => (float) $d->amount,
                'applied' => round((float) $d->amount - $d->remaining(), 2),
                'remaining' => $d->remaining(),
                'method' => $d->method,
                'reference' => $d->reference,
                'received_by' => $d->receiver?->name,
                'received_by_id' => $d->received_by,
                'received_at' => $d->received_at?->toDateTimeString(),
                'status' => $d->status,
                'reversed_reason' => $d->reversed_reason,
            ]);

        $held = PatientDeposit::where('status', 'posted')->get()
            ->sum(fn (PatientDeposit $d) => $d->remaining());

        return Inertia::render('Billing/Deposits', [
            'rows' => $rows,
            'filters' => ['status' => $status, 'q' => $q, 'from' => $from, 'to' => $to],
            'stats' => [
                'open' => PatientDeposit::where('status', 'posted')->count(),
                'held' => round((float) $held, 2),
                'taken_today' => (float) PatientDeposit::whereDate('received_at', today())->sum('amount'),
            ],
            // A9.6 — per-company method config (enabled set + labels).
            'paymentMethods' => Payment::methodOptions($request->user()->company_id),
            'referenceRequired' => Payment::referenceRequired($request->user()->company_id),
        ]);
    }

    /** Patient picker feed — facility-scoped, minimal fields (S-13). */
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
                    'id' => $p->id, 'mrn' => $p->mrn,
                    'first_name' => $p->first_name, 'last_name' => $p->last_name,
                    'name' => $p->fullName(),
                    'date_of_birth' => $p->dob?->toDateString(),
                    'phone' => $p->phone,
                ])
            : collect();

        return response()->json(['rows' => $rows]);
    }

    /** Take advance money — F-6 shift-bound, F-5 idempotent. */
    public function store(Request $request, ChargeService $charges): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'patient_id' => ['required', 'integer',
                Rule::exists('patients', 'id')
                    ->where('company_id', $user->company_id)
                    ->where('branch_id', $user->branch_id)
                    ->whereNull('merged_into_id')->whereNull('deleted_at')],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'method' => ['required', Rule::in(Payment::enabledMethods($user->company_id))],
            'reference' => [
                'nullable', 'string', 'max:60',
                Rule::requiredIf(fn () => in_array($request->input('method'), Payment::referenceRequired($user->company_id), true)),
            ],
            'client_ref' => ['nullable', 'string', 'max:64'],
        ], [
            'reference.required' => 'A transaction reference is required for this method.',
        ]);

        try {
            $deposit = $charges->collectDeposit(
                Patient::findOrFail($data['patient_id']),
                (float) $data['amount'], $data['method'], $user,
                $data['reference'] ?? null, $data['client_ref'] ?? null);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Deposit {$deposit->deposit_number} received.");
    }

    /** Apply deposit money onto an open invoice → a 'deposit'-method
     *  RCP receipt. */
    public function apply(Request $request, PatientDeposit $deposit, ChargeService $charges): RedirectResponse
    {
        abort_unless(PatientDeposit::whereKey($deposit->id)->exists(), 404);
        $data = $request->validate([
            'invoice_id' => ['required', 'integer',
                Rule::exists('invoices', 'id')->where('company_id', $request->user()->company_id)],
            'amount' => ['required', 'numeric', 'gt:0'],
        ]);

        try {
            $charges->applyDeposit(
                $deposit, Invoice::findOrFail($data['invoice_id']),
                (float) $data['amount'], $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Deposit applied — the receipt posts onto the invoice.');
    }

    /** Reverse an untouched deposit — Z-4 second user, F-1 status. */
    public function reverse(Request $request, PatientDeposit $deposit, ChargeService $charges): RedirectResponse
    {
        abort_unless(PatientDeposit::whereKey($deposit->id)->exists(), 404);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300']]);

        try {
            $charges->reverseDeposit($deposit, $data['reason'], $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Deposit {$deposit->deposit_number} reversed.");
    }
}
