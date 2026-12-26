<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Services\AuditLogger;
use App\Services\Dhis2ExportService;
use App\Services\Dhis2PushService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** B14.10 — V-13 outbound half of the MoH/DHIS2 export: the endpoint
 *  config + the live POST of the dataValueSet. Config rides the same
 *  pageKey (B14.10.export) as the file export — it's the same
 *  delivery surface. The API token is write-only: the form sends
 *  `api_token_set`, never the stored secret. */
class Dhis2OutboundController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['boolean'],
            'endpoint_url' => ['nullable', 'url', 'max:255'],
            'api_token' => ['nullable', 'string', 'max:255'],
        ]);
        $data['enabled'] = (bool) ($data['enabled'] ?? false);

        $companyId = $request->user()->company_id;
        $current = Dhis2PushService::config($companyId);

        $token = trim((string) ($data['api_token'] ?? '')) !== ''
            ? trim($data['api_token']) : $current['api_token'];
        $endpoint = trim((string) ($data['endpoint_url'] ?? ''));

        if ($data['enabled']) {
            if (blank($endpoint)) {
                return back()->withErrors(['endpoint_url' => 'A live push needs the DHIS2 instance URL.']);
            }
            if (blank($token)) {
                return back()->withErrors(['api_token' => 'A live push needs a DHIS2 API token.']);
            }
        }

        $new = [
            'enabled' => $data['enabled'],
            'endpoint_url' => $endpoint,
            'api_token' => $token,
        ];

        Setting::set(Dhis2PushService::SETTING, $new, $companyId, 'json', 'reporting');

        AuditLogger::record('update', null,
            old: collect($current)->except('api_token')->all(),
            new: collect($new)->except('api_token')->all() + ['api_token' => $token !== '' ? 'set' : 'blank'],
            module: 'reporting', pageKey: 'B14.10',
            reason: 'DHIS2 outbound reconfigured');

        return back()->with('success', 'DHIS2 outbound settings saved.');
    }

    public function push(Request $request, Dhis2ExportService $export, Dhis2PushService $outbound): RedirectResponse
    {
        $data = $request->validate([
            'month' => ['required', 'date_format:Y-m'],
        ]);

        try {
            $push = $outbound->push($data['month'], $request->user(), $export);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with(
            $push->status === 'sent' ? 'success' : 'error',
            $push->status === 'sent'
                ? "Pushed {$push->datavalues} data values for {$push->period} to DHIS2."
                : "DHIS2 push for {$push->period} failed — {$push->error}"
        );
    }
}
