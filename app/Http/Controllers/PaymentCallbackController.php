<?php

namespace App\Http\Controllers;

use App\Models\IntegrationKey;
use App\Services\PaymentGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** V-13 — the payment gateway's callback. The caller authenticates
 *  by a `payment`-scope IntegrationKey (integration.key middleware —
 *  tenant context is already the key's company+branch); the payload
 *  only ever names OUR provider_ref, so a valid credential can still
 *  never touch another tenant's request or write outside the one
 *  defined mapping (settle via ChargeService).
 *
 *  Payload: {reference: PRQ…, status: paid|failed, txn_ref?: string,
 *            error?: string} */
class PaymentCallbackController extends Controller
{
    public function store(Request $request, PaymentGateway $gateway): JsonResponse
    {
        /** @var IntegrationKey $key */
        $key = $request->attributes->get('integration_key');

        $data = $request->validate([
            'reference' => ['required', 'string', 'max:60'],
            'status' => ['required', Rule::in(['paid', 'failed'])],
            'txn_ref' => ['nullable', 'string', 'max:80'],
            'error' => ['nullable', 'string', 'max:300'],
        ]);

        try {
            $req = $gateway->handleCallback($key, $data);
        } catch (ValidationException $e) {
            return response()->json([
                'message' => collect($e->errors())->flatten()->first(),
                'errors' => $e->errors(),
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'payment_request' => [
                'reference' => $req->provider_ref,
                'status' => $req->status,
            ],
        ]);
    }
}
