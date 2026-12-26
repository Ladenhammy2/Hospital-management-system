<?php

namespace App\Services;

use App\Models\IntegrationKey;
use App\Models\Invoice;
use App\Models\PaymentRequest;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Setting;
use App\Models\User;
use App\Models\NumberSequence;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** V-13 outbound — the payment gateway. Per-company config lives in
 *  Setting key `payment.gateway`: {enabled, provider, endpoint_url,
 *  api_key, method}.
 *
 *  Two providers: `log` writes the request to laravel.log (dev —
 *  the callback still has to arrive to settle) and `generic_http`
 *  POSTs {reference, invoice, amount, phone} + Bearer key at the
 *  configured endpoint.
 *
 *  Direction note: outbound initiation authenticates with OUR stored
 *  api_key (the secret stays write-only in config); the INBOUND
 *  callback (`POST /api/payments/callback`) authenticates the provider
 *  by a `payment`-scope IntegrationKey — same machinery as analyzer
 *  ingest. A callback can never write outside the key's company, and
 *  settlement itself goes through ChargeService — never a parallel
 *  money path. */
class PaymentGateway
{
    public const PROVIDERS = [
        'log' => 'Log driver — dev/dry-run; the callback still settles',
        'generic_http' => 'Generic HTTP — POST initiation JSON + Bearer key',
    ];

    protected const SETTING = 'payment.gateway';
    protected const ROLE_NAME = 'Payment Gateway';

    public static function config(?int $companyId): array
    {
        $stored = Setting::get(self::SETTING, [], $companyId);

        return [
            'enabled' => (bool) ($stored['enabled'] ?? false),
            'provider' => $stored['provider'] ?? 'log',
            'endpoint_url' => $stored['endpoint_url'] ?? '',
            'api_key' => $stored['api_key'] ?? '',
            'method' => $stored['method'] ?? 'mobile',
        ];
    }

    /** Cashier-initiated: raise a payment request on an open invoice
     *  and push it at the provider. The request sits `initiated`
     *  until the callback settles or fails it — nothing here marks
     *  money moved; only the callback does. */
    public function initiate(Invoice $invoice, ?string $phone, User $actor): PaymentRequest
    {
        $config = static::config($invoice->company_id);
        if (! $config['enabled']) {
            throw ValidationException::withMessages([
                'gateway' => 'The payment gateway is disabled — configure it under Settings → Payment Gateway.',
            ]);
        }
        if ($invoice->status === 'cancelled') {
            throw ValidationException::withMessages(['invoice' => 'Invoice is cancelled.']);
        }
        if ($invoice->isSponsorBilled()) {
            throw ValidationException::withMessages([
                'invoice' => 'This bill sits on the sponsor — gateway requests are for patient-papered bills.',
            ]);
        }
        // B9.12, same as the till: a covered patient's paper is the
        // sponsor's — the gateway can't take it either.
        if (! $invoice->collect_at_till
            && $invoice->patient?->sponsors()->current()->exists()) {
            throw ValidationException::withMessages([
                'invoice' => 'This patient has current sponsor coverage — the gateway cannot take this bill.',
            ]);
        }
        $due = (float) $invoice->total - (float) $invoice->paid_total;
        if ($due <= 0) {
            throw ValidationException::withMessages(['invoice' => 'Nothing outstanding on this invoice.']);
        }

        // Only one open request per invoice — a second click returns
        // the live one, never a duplicate provider charge.
        $open = PaymentRequest::where('invoice_id', $invoice->id)->where('status', 'initiated')->first();
        if ($open) {
            return $open;
        }

        $request = PaymentRequest::create([
            'invoice_id' => $invoice->id,
            'patient_id' => $invoice->patient_id,
            'amount' => $due,
            'method' => $config['method'],
            'provider' => $config['provider'],
            'provider_ref' => NumberSequence::next($invoice->company_id, 'PRQ'),
            'payer_phone' => $phone,
            'initiated_by' => $actor->id,
            'initiated_at' => now(),
        ]);

        $error = $this->send($request, $config);
        if ($error !== null) {
            $request->forceFill(['status' => 'failed', 'failed_at' => now(), 'last_error' => $error])->save();
        }

        AuditLogger::record('create', $request,
            new: [
                'invoice' => $invoice->invoice_number, 'amount' => (float) $request->amount,
                'provider' => $request->provider, 'ref' => $request->provider_ref,
                'status' => $request->status,
            ],
            module: 'billing', pageKey: 'B9.3',
            reason: "Gateway payment request {$request->provider_ref} for {$invoice->invoice_number}");

        return $request->fresh();
    }

    /** V-13 inbound half: the provider's callback, already
     *  authenticated by a `payment`-scope key (tenant context = the
     *  key's company+branch). Idempotent — a replay returns the same
     *  outcome, never a second settlement. */
    public function handleCallback(IntegrationKey $key, array $data): PaymentRequest
    {
        $request = PaymentRequest::withoutGlobalScopes()
            ->where('company_id', $key->company_id)
            ->where('provider_ref', $data['reference'])
            ->first();
        if (! $request) {
            AuditLogger::record('denied', null,
                new: ['reference' => $data['reference'], 'key' => $key->name],
                module: 'billing', pageKey: 'B9.3',
                reason: 'Payment callback for an unknown reference');

            throw ValidationException::withMessages(['reference' => 'Unknown payment request reference.']);
        }

        $request->forceFill([
            'response' => $data,
            'provider_txn_ref' => $data['txn_ref'] ?? $request->provider_txn_ref,
        ])->save();

        // Terminal states are sticky — a replay/late failure can't
        // un-settle or re-settle the request.
        if (! $request->isOpen()) {
            return $request;
        }

        if (($data['status'] ?? null) === 'failed') {
            $request->forceFill([
                'status' => 'failed', 'failed_at' => now(),
                'last_error' => $data['error'] ?? 'Provider reported failure.',
            ])->save();

            return $request->fresh();
        }

        // status=paid — settle through the cashier path's invariants.
        // client_ref = our provider_ref → V-8 makes a second 'paid'
        // callback return the SAME payment row.
        try {
            $payment = app(ChargeService::class)->recordGatewayPayment(
                $request->invoice, (float) $request->amount, $request->method,
                $this->actor($key->company_id, $key->branch_id),
                $request->provider_txn_ref ?? $request->provider_ref,
                $request->provider_ref,
            );
        } catch (ValidationException $e) {
            // e.g. the invoice was cash-settled at the till meanwhile —
            // the request closes as failed-with-reason, money stays
            // with the provider (refund path is manual).
            $request->forceFill([
                'status' => 'failed', 'failed_at' => now(),
                'last_error' => collect($e->errors())->flatten()->first(),
            ])->save();

            return $request->fresh();
        }

        $request->forceFill(['status' => 'paid', 'paid_at' => now()])->save();

        AuditLogger::record('update', $request,
            new: ['status' => 'paid', 'txn' => $request->provider_txn_ref, 'payment_id' => $payment->id],
            module: 'billing', pageKey: 'B9.3',
            reason: "Gateway callback settled {$request->provider_ref} → {$payment->receipt_number}");

        return $request->fresh();
    }

    /** The provider transport — returns an error string or null. */
    protected function send(PaymentRequest $request, array $config): ?string
    {
        if ($config['provider'] === 'log') {
            Log::channel('single')->info('[payment-gateway] request', [
                'ref' => $request->provider_ref, 'invoice' => $request->invoice?->invoice_number,
                'amount' => (float) $request->amount, 'phone' => $request->payer_phone,
            ]);

            return null;
        }

        try {
            $response = Http::withToken($config['api_key'])
                ->acceptJson()->timeout(15)
                ->post($config['endpoint_url'], [
                    'reference' => $request->provider_ref,
                    'invoice' => $request->invoice?->invoice_number,
                    'amount' => (float) $request->amount,
                    'currency' => config('clinic.currency', 'KES'),
                    'phone' => $request->payer_phone,
                ]);
        } catch (\Throwable $e) {
            return 'Transport error: '.$e->getMessage();
        }

        if (! $response->successful()) {
            return "Provider rejected the request (HTTP {$response->status()}).";
        }

        $request->forceFill(['response' => $response->json()])->save();

        return null;
    }

    /** The machine service-account recorded as `received_by` on
     *  gateway payments — a locked user, same shape as the analyzer
     *  account: a real actor in the audit, never a login. */
    protected function actor(int $companyId, int $branchId): User
    {
        $role = Role::withoutGlobalScopes()
            ->where('name', self::ROLE_NAME)->where('company_id', $companyId)->first();
        if (! $role) {
            $role = new Role;
            $role->forceFill([
                'name' => self::ROLE_NAME, 'company_id' => $companyId,
                'data_scope' => 'facility', 'is_system' => false, 'active' => true,
            ]);
            $role->save();
        }

        $user = User::withoutGlobalScopes()->firstOrCreate(
            ['email' => "payment-gateway.{$companyId}@gateway.invalid"],
            ['name' => 'Payment Gateway', 'password' => bcrypt(Str::random(48))]);
        $user->forceFill([
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'status' => 'locked',          // a machine credential — never logs in
            'primary_role_id' => $role->id,
            'username' => "payment_gateway_{$companyId}",
        ])->save();

        return $user;
    }
}
