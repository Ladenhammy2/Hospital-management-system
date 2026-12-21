<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\InvoiceDiscount;
use App\Services\ChargeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** B9.6 — discount / waiver approval (F-4). Request carries kind +
 *  mode + value + mandatory reason; a DIFFERENT user approves (Z-4 —
 *  no self-approval override: waivers are exactly the money-leak the
 *  two-person rule exists for) and the approval posts a negative
 *  invoice line so the ledger stays the truth (F-1/F-10). */
class BillingDiscountController extends Controller
{
    public function store(Request $request, Invoice $invoice, ChargeService $charges): RedirectResponse
    {
        abort_unless(Invoice::whereKey($invoice->id)->exists(), 404);
        $data = $request->validate([
            'kind' => ['required', Rule::in(InvoiceDiscount::KINDS)],
            'mode' => ['required', Rule::in(InvoiceDiscount::MODES)],
            'value' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'reason' => ['required', 'string', 'min:3', 'max:300'],
        ]);

        try {
            $charges->requestDiscount(
                $invoice, $data['kind'], $data['mode'],
                (float) $data['value'], $data['reason'], $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Discount requested — pending a second user\'s approval.');
    }

    public function approve(Request $request, InvoiceDiscount $discount, ChargeService $charges): RedirectResponse
    {
        abort_unless(InvoiceDiscount::whereKey($discount->id)->exists(), 404);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:300']]);

        try {
            $charges->approveDiscount($discount, $data['note'] ?? null, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Discount approved — the bill is reduced by a ledger line.');
    }

    public function reject(Request $request, InvoiceDiscount $discount, ChargeService $charges): RedirectResponse
    {
        abort_unless(InvoiceDiscount::whereKey($discount->id)->exists(), 404);
        $data = $request->validate(['note' => ['required', 'string', 'min:3', 'max:300']]);

        try {
            $charges->rejectDiscount($discount, $data['note'], $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Discount rejected.');
    }
}
