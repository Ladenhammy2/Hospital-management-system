<?php

namespace App\Services;

use App\Models\Dhis2Push;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

/** V-13 outbound — delivers B14.10's dataValueSet to a live DHIS2
 *  instance. Per-company config lives in Setting key `dhis2.outbound`:
 *  {enabled, endpoint_url, api_token} — the endpoint is the instance
 *  base (https://dhis2.example); the POST goes to
 *  `{endpoint}/api/dataValueSets` with the token as the `ApiToken`
 *  header (DHIS2 personal-access-token auth). The token is write-only
 *  in the settings form — same contract as the SMS gateway key.
 *
 *  Every attempt — sent or failed — lands in `dhis2_pushes` with the
 *  endpoint's import summary echoed back, so the audit trail shows
 *  what the ministry instance accepted/imported/ignored. */
class Dhis2PushService
{
    public const SETTING = 'dhis2.outbound';

    public static function config(?int $companyId): array
    {
        $stored = Setting::get(self::SETTING, [], $companyId);

        return [
            'enabled' => (bool) ($stored['enabled'] ?? false),
            'endpoint_url' => $stored['endpoint_url'] ?? '',
            'api_token' => $stored['api_token'] ?? '',
        ];
    }

    /** POST one month's dataValueSet at the configured endpoint.
     *  Always records a Dhis2Push row; returns it. Throws only for a
     *  disabled/unconfigured gateway — the caller sees that before
     *  any row is written. */
    public function push(string $month, ?User $actor, Dhis2ExportService $export, ?int $companyId = null): Dhis2Push
    {
        $companyId ??= $actor?->company_id;
        $config = static::config($companyId);
        if (! $config['enabled'] || blank($config['endpoint_url']) || blank($config['api_token'])) {
            throw ValidationException::withMessages([
                'outbound' => 'DHIS2 outbound is not configured — set the endpoint and API token on this page first.',
            ]);
        }

        $dataset = $export->dataset($month);
        $payload = $export->payload($dataset);
        $endpoint = rtrim($config['endpoint_url'], '/').'/api/dataValueSets';

        $status = 'sent';
        $summary = null;
        $error = null;

        try {
            $response = Http::withHeaders(['ApiToken' => $config['api_token']])
                ->acceptJson()->timeout(30)
                ->post($endpoint, $payload);
        } catch (\Throwable $e) {
            $response = null;
            $status = 'failed';
            $error = 'Transport error: '.$e->getMessage();
        }

        if ($response !== null) {
            $summary = $response->json();
            if (! $response->successful()) {
                $status = 'failed';
                $error = "DHIS2 rejected the dataset (HTTP {$response->status()}).";
            } elseif (($summary['status'] ?? null) === 'ERROR') {
                $status = 'failed';
                $error = 'DHIS2 import summary reported ERROR — see the echoed summary.';
            }
        }

        $push = Dhis2Push::create([
            'branch_id' => $actor?->branch_id,
            'period' => $dataset['month'],
            'status' => $status,
            'datavalues' => count($dataset['dataValues']),
            'import_summary' => $summary,
            'error' => $error,
            'pushed_by' => $actor?->id,
            'pushed_at' => now(),
        ]);

        AuditLogger::record('export', $push,
            new: [
                'period' => $push->period, 'status' => $push->status,
                'values' => $push->datavalues, 'endpoint' => $endpoint,
            ],
            module: 'reporting', pageKey: 'B14.10',
            reason: "DHIS2 dataValueSet push for {$push->period} → {$push->status}");

        return $push;
    }
}
