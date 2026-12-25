<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Services\AuditLogger;
use App\Services\SmsGateway;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** A10.4 — SMS gateway settings. Provider is a fixed vocabulary
 *  (`SmsGateway::PROVIDERS`); credentials/config live in Setting key
 *  `sms.gateway` per company. The api key is write-only — the form
 *  sends `api_key_set`, never the stored secret. `flush` runs the
 *  same dispatch the scheduler does, scoped to this company. */
class GatewaySettingsController extends Controller
{
    public function index(Request $request, SmsGateway $gateway): Response
    {
        AuditLogger::record('view', null, module: 'security', pageKey: 'A10.4',
            reason: 'SMS gateway settings viewed');

        $companyId = $request->user()->company_id;
        $config = SmsGateway::config($companyId);
        $stats = $gateway->stats($companyId);

        return Inertia::render('Settings/SmsGateway', [
            'config' => [
                'enabled' => $config['enabled'],
                'provider' => $config['provider'],
                'sender_id' => $config['sender_id'],
                'endpoint_url' => $config['endpoint_url'],
                'api_key_set' => $config['api_key'] !== '',
            ],
            'providerOptions' => collect(SmsGateway::PROVIDERS)
                ->map(fn ($desc, $key) => ['value' => $key, 'label' => $key, 'hint' => $desc])
                ->values()->all(),
            'stats' => [
                'pending' => (int) ($stats['pending'] ?? 0),
                'sent' => (int) ($stats['sent'] ?? 0),
                'failed' => (int) ($stats['failed'] ?? 0),
                'skipped' => (int) ($stats['skipped'] ?? 0),
            ],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['boolean'],
            'provider' => ['required', Rule::in(array_keys(SmsGateway::PROVIDERS))],
            'sender_id' => ['nullable', 'string', 'max:20'],
            'api_key' => ['nullable', 'string', 'max:255'],
            'endpoint_url' => ['nullable', 'url', 'max:255'],
        ]);
        $data['enabled'] = (bool) ($data['enabled'] ?? false);

        $companyId = $request->user()->company_id;
        $current = SmsGateway::config($companyId);

        // Blank api_key = keep the stored one (write-only secret).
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
            'sender_id' => trim((string) ($data['sender_id'] ?? '')),
            'api_key' => $key,
            'endpoint_url' => trim((string) ($data['endpoint_url'] ?? '')),
        ];

        Setting::set('sms.gateway', $new, $companyId, 'json', 'messaging');

        AuditLogger::record('update', null,
            old: collect($current)->except('api_key')->all(),
            new: collect($new)->except('api_key')->all() + ['api_key' => $key !== '' ? 'set' : 'blank'],
            module: 'security', pageKey: 'A10.4',
            reason: 'SMS gateway reconfigured');

        return back()->with('success', 'SMS gateway settings saved.');
    }

    /** Manual flush — same dispatch the scheduler runs. */
    public function flush(Request $request, SmsGateway $gateway): RedirectResponse
    {
        $tally = $gateway->dispatchDue($request->user()->company_id);

        AuditLogger::record('update', null, new: $tally,
            module: 'security', pageKey: 'A10.4',
            reason: 'Manual reminder dispatch');

        return back()->with('success',
            "Dispatch: {$tally['sent']} sent, {$tally['failed']} failed, "
            ."{$tally['skipped']} skipped, {$tally['deferred']} deferred (gateway off).");
    }
}
