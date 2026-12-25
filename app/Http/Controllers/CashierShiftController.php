<?php

namespace App\Http\Controllers;

use App\Models\CashierCounter;
use App\Models\CashierShift;
use App\Services\CashierShiftService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** B9.8 — cashier shifts (F-6). Cashiers open/close their own till;
 *  supervisors (B9.8.approve) see every shift in the branch and sign
 *  off closed ones. All writes go through CashierShiftService (K-4). */
class CashierShiftController extends Controller
{
    public function index(Request $request, CashierShiftService $svc): Response
    {
        $user = $request->user();
        $supervisor = $user->hasPermission('B9.8', 'approve');
        $status = $request->string('status')->toString();
        $from = $request->date('from')?->toDateString();
        $to = $request->date('to')?->toDateString();
        if ($from && $to && $to < $from) {
            [$from, $to] = [$to, $from];
        }

        $query = CashierShift::with('cashier:id,name')
            ->when(! $supervisor, fn ($q) => $q->where('cashier_id', $user->id))
            ->when(in_array($status, CashierShift::STATUSES, true), fn ($q) => $q->where('status', $status))
            ->when($from, fn ($q) => $q->whereDate('opened_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('opened_at', '<=', $to))
            ->orderByDesc('id')->limit(200);

        $rows = $query->get()->map(fn (CashierShift $s) => [
            'id' => $s->id,
            'number' => $s->shift_number,
            'cashier' => $s->cashier?->name,
            'counter' => $s->counter,
            'opened_at' => $s->opened_at?->toDateTimeString(),
            'closed_at' => $s->closed_at?->toDateTimeString(),
            'opening_float' => (float) $s->opening_float,
            'expected' => $s->isOpen() ? $s->expectedCash() : (float) $s->expected_cash,
            'declared' => $s->declared_cash !== null ? (float) $s->declared_cash : null,
            'variance' => $s->variance !== null ? (float) $s->variance : null,
            'status' => $s->status,
        ]);

        return Inertia::render('Shifts/Index', [
            'rows' => $rows,
            'filters' => ['status' => $status, 'from' => $from, 'to' => $to],
            'ownOpenShift' => fn () => $svc->openShiftFor($user)?->only('id', 'shift_number', 'counter', 'opened_at'),
            // A9.11 — the open dialog offers the counter master; an
            // empty master falls back to free text in the form.
            'counterOptions' => CashierCounter::forBranch($user->branch_id)
                ->where('active', true)->orderBy('display_order')->orderBy('name')
                ->pluck('name'),
            'supervisor' => $supervisor,
            'stats' => [
                'open' => CashierShift::where('status', 'open')->count(),
                'awaiting_approval' => CashierShift::where('status', 'closed')->count(),
            ],
        ]);
    }

    public function show(Request $request, CashierShift $cashierShift): Response
    {
        $user = $request->user();
        // Counter/shift scope — owner, or a supervisor of this branch.
        abort_unless(
            (int) $cashierShift->cashier_id === (int) $user->id
                || $user->hasPermission('B9.8', 'approve'),
            404
        );

        $cashierShift->load([
            'cashier:id,name', 'closedBy:id,name', 'approvedBy:id,name',
            'payments' => fn ($q) => $q->orderByDesc('id'),
            'payments.invoice:id,invoice_number',
            'refunds' => fn ($q) => $q->orderByDesc('id'),
            'refunds.invoice:id,invoice_number',
        ]);

        return Inertia::render('Shifts/Show', [
            'shift' => [
                'id' => $cashierShift->id,
                'number' => $cashierShift->shift_number,
                'cashier' => $cashierShift->cashier?->name,
                'cashier_id' => $cashierShift->cashier_id,
                'counter' => $cashierShift->counter,
                'status' => $cashierShift->status,
                'opening_float' => (float) $cashierShift->opening_float,
                'expected' => $cashierShift->expectedCash(), // live — a close could still change it
                'declared' => $cashierShift->declared_cash !== null ? (float) $cashierShift->declared_cash : null,
                'variance' => $cashierShift->variance !== null ? (float) $cashierShift->variance : null,
                'variance_reason' => $cashierShift->variance_reason,
                'note' => $cashierShift->note,
                'opened_at' => $cashierShift->opened_at?->toDateTimeString(),
                'closed_by' => $cashierShift->closedBy?->name,
                'closed_at' => $cashierShift->closed_at?->toDateTimeString(),
                'approved_by' => $cashierShift->approvedBy?->name,
                'approved_at' => $cashierShift->approved_at?->toDateTimeString(),
                'approval_note' => $cashierShift->approval_note,
                'own' => (int) $cashierShift->cashier_id === (int) $user->id,
            ],
            'payments' => $cashierShift->payments->map(fn ($p) => [
                'id' => $p->id,
                'receipt' => $p->receipt_number,
                'invoice' => $p->invoice?->invoice_number,
                'amount' => (float) $p->amount,
                'method' => $p->method,
                'at' => $p->received_at?->toDateTimeString(),
                'status' => $p->status,
            ])->all(),
            'refunds' => $cashierShift->refunds->map(fn ($r) => [
                'id' => $r->id,
                'number' => $r->refund_number,
                'invoice' => $r->invoice?->invoice_number,
                'amount' => (float) $r->amount,
                'method' => $r->method,
                'at' => $r->refunded_at?->toDateTimeString(),
                'status' => $r->status,
            ])->all(),
        ]);
    }

    public function open(Request $request, CashierShiftService $svc): RedirectResponse
    {
        $data = $request->validate([
            'opening_float' => ['required', 'numeric', 'gte:0'],
            'counter' => ['nullable', 'string', 'max:60'],
            'note' => ['nullable', 'string', 'max:300'],
        ]);

        $shift = $svc->openShift($request->user(), (float) $data['opening_float'],
            $data['counter'] ?? null, $data['note'] ?? null);

        return to_route('shifts.index')->with('success', "Shift {$shift->shift_number} opened.");
    }

    public function close(Request $request, CashierShift $cashierShift, CashierShiftService $svc): RedirectResponse
    {
        $data = $request->validate([
            'declared_cash' => ['required', 'numeric', 'gte:0'],
            'variance_reason' => ['nullable', 'string', 'min:3', 'max:300'],
        ]);

        $svc->closeShift($cashierShift, (float) $data['declared_cash'],
            $data['variance_reason'] ?? null, $request->user());

        return back()->with('success', "Shift {$cashierShift->shift_number} closed — awaiting supervisor approval.");
    }

    public function approve(Request $request, CashierShift $cashierShift, CashierShiftService $svc): RedirectResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:300']]);

        $svc->approveShift($cashierShift, $data['note'] ?? null, $request->user());

        return back()->with('success', "Shift {$cashierShift->shift_number} approved.");
    }
}
