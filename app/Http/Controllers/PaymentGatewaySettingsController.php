<?php

namespace App\Http\Controllers;

use App\Models\PaymentRequest;
use App\Models\Setting;
use App\Services\AuditLogger;
use App\Services\PaymentGateway;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** A9.22 — payment gateway settings. Provider is a fixed vocabulary
 *  (`PaymentGateway::PROVIDERS`); credentials live in Setting key
 *  `payment.gateway` per company. The api key is write-only — the
 *  form sends `api_key_set`, never the stored secret. `method` is the
 *  Payment method the callback settles as (mobile/card/bank — cash
 *  can never come back from a provider). */
class PaymentGatewaySettingsController extends Controller
{
    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'security', pageKey: 'A9.22',
            reason: 'Payment gateway settings viewed');

        $companyId = $request->user()->company_id;
        $config = PaymentGateway::config($companyId);

        $requests = PaymentRequest::orderByDesc('id')->limit(10)->get();

        return Inertia::render('Settings/PaymentGateway', [
            'config' => [
                'enabled' => $config['enabled'],
                'provider' => $config['provider'],
                'method' => $config['method'],
                'endpoint_url' => $config['endpoint_url'],
                'api_key_set' => $config['api_key'] !== '',
            ],
            'providerOptions' => collect(PaymentGateway::PROVIDERS)
                ->map(fn ($desc, $key) => ['value' => $key, 'label' => $key, 'hint' => $desc])
                ->values()->all(),
            'methodOptions' => [
                ['value' => 'mobile', 'label' => 'Mobile money'],
                ['value' => 'card', 'label' => 'Card'],
                ['value' => 'bank', 'label' => 'Bank transfer'],
            ],
            'stats' => [
                'initiated' => PaymentRequest::where('status', 'initiated')->count(),
                'paid' => PaymentRequest::where('status', 'paid')->count(),
                'failed' => PaymentRequest::where('status', 'failed')->count(),
            ],
            'requests' => $requests->map(fn ($r) => [
                'id' => $r->id, 'ref' => $r->provider_ref,
                'invoice' => $r->invoice?->invoice_number,
                'amount' => (float) $r->amount, 'method' => $r->method,
                'status' => $r->status, 'error' => $r->last_error,
                'initiated_by' => $r->initiatedBy?->name,
                'initiated_at' => $r->initiated_at?->toDateTimeString(),
            ])->all(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['boolean'],
            'provider' => ['required', Rule::in(array_keys(PaymentGateway::PROVIDERS))],
            'method' => ['required', Rule::in(['mobile', 'card', 'bank'])],
            'api_key' => ['nullable', 'string', 'max:255'],
            'endpoint_url' => ['nullable', 'url', 'max:255'],
        ]);
        $data['enabled'] = (bool) ($data['enabled'] ?? false);

        $companyId = $request->user()->company_id;
        $current = PaymentGateway::config($companyId);

        $key = trim((string) ($data['api_key'] ?? '')) !== ''
            ? trim($data['api_key']) : $current['api_key'];

        if ($data['enabled'] && $data['provider'] === 'generic_http') {
            if (blank($data['endpoint_url'] ?? null)) {
                return back()->withErrors(['endpoint_url' => 'A generic-HTTP gateway needs its endpoint URL.']);
            }
            if (blank($key)) {
                return back()->withErrors(['api_key' => 'A generic-HTTP gateway needs an API key.']);
            }
        }

        $new = [
            'enabled' => $data['enabled'],
            'provider' => $data['provider'],
            'method' => $data['method'],
            'api_key' => $key,
            'endpoint_url' => trim((string) ($data['endpoint_url'] ?? '')),
        ];

        Setting::set('payment.gateway', $new, $companyId, 'json', 'billing');

        AuditLogger::record('update', null,
            old: collect($current)->except('api_key')->all(),
            new: collect($new)->except('api_key')->all() + ['api_key' => $key !== '' ? 'set' : 'blank'],
            module: 'security', pageKey: 'A9.22',
            reason: 'Payment gateway reconfigured');

        return back()->with('success', 'Payment gateway settings saved.');
    }
}
