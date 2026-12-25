<?php

namespace App\Services;

use App\Models\AppointmentReminder;
use App\Models\Setting;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/** A10.4 — SMS gateway. Per-company config lives in Setting key
 *  `sms.gateway`: {enabled, provider, sender_id, api_key,
 *  endpoint_url}. The provider list is a fixed vocabulary —
 *  `log` writes the message to the Laravel log (dev/dry-run driver,
 *  genuinely "delivers" to the file) and `generic_http` POSTs
 *  {to, from, body} JSON with a Bearer key to a configured endpoint.
 *
 *  `dispatchDue` is the flush the scheduler (`reminders:dispatch`)
 *  and the settings page's send-now both call: due `pending` rows
 *  become `sent` / `failed` / `skipped` — nothing is faked, a
 *  disabled gateway leaves rows pending (deferred, not killed). */
class SmsGateway
{
    public const PROVIDERS = [
        'log' => 'Log file — writes messages to storage/logs (dev / dry-run)',
        'generic_http' => 'Generic HTTP — POST {to,from,body} + Bearer key',
    ];

    public const MAX_ATTEMPTS = 3;

    /** Per-company gateway config; absent = disabled with stock shape. */
    public static function config(?int $companyId = null): array
    {
        $stored = Setting::get('sms.gateway', [], $companyId);

        return [
            'enabled' => (bool) ($stored['enabled'] ?? false),
            'provider' => array_key_exists($stored['provider'] ?? '', self::PROVIDERS)
                ? $stored['provider'] : 'log',
            'sender_id' => trim((string) ($stored['sender_id'] ?? '')),
            'api_key' => (string) ($stored['api_key'] ?? ''),
            'endpoint_url' => trim((string) ($stored['endpoint_url'] ?? '')),
        ];
    }

    /** Flush due reminders. Company-scoped when asked (the settings
     *  page's send-now flushes only the actor's company); the CLI
     *  flush passes null and walks every company, loading each
     *  company's config once. Returns a tally. */
    public function dispatchDue(?int $companyId = null, int $limit = 200): array
    {
        $due = AppointmentReminder::withoutCompanyScope(fn () => AppointmentReminder::query()
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
            ->where('status', 'pending')
            ->where('scheduled_for', '<=', now())
            ->orderBy('scheduled_for')
            ->limit($limit)
            ->get());

        $tally = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'deferred' => 0];
        $configs = [];

        foreach ($due as $reminder) {
            $config = $configs[$reminder->company_id] ??= static::config($reminder->company_id);

            if (! $config['enabled']) {
                $tally['deferred']++;

                continue;
            }

            if (blank($reminder->phone)) {
                // Unsendable forever — park it, don't retry.
                $reminder->forceFill([
                    'status' => 'skipped', 'attempts' => $reminder->attempts + 1,
                    'last_error' => 'No patient phone number',
                ])->save();
                $tally['skipped']++;

                continue;
            }

            try {
                $this->send($reminder, $config);
                $reminder->forceFill([
                    'status' => 'sent', 'sent_at' => now(),
                    'attempts' => $reminder->attempts + 1, 'last_error' => null,
                ])->save();
                $tally['sent']++;
            } catch (\Throwable $e) {
                $attempts = $reminder->attempts + 1;
                $reminder->forceFill([
                    // Retry until MAX_ATTEMPTS, then the row dies as failed.
                    'status' => $attempts >= self::MAX_ATTEMPTS ? 'failed' : 'pending',
                    'attempts' => $attempts,
                    'last_error' => mb_substr($e->getMessage(), 0, 500),
                ])->save();
                $tally['failed']++;
            }
        }

        return $tally;
    }

    /** Queue-depth snapshot for the settings page. */
    public function stats(?int $companyId = null): Collection
    {
        return AppointmentReminder::withoutCompanyScope(fn () => AppointmentReminder::query()
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
            ->selectRaw('status, count(*) as n')
            ->groupBy('status')->pluck('n', 'status'));
    }

    protected function send(AppointmentReminder $reminder, array $config): void
    {
        match ($config['provider']) {
            'generic_http' => $this->sendHttp($reminder, $config),
            default => $this->sendLog($reminder, $config),
        };
    }

    /** Dev/dry-run driver — the message lands in laravel.log exactly
     *  as a provider would receive it (incl. sender id). */
    protected function sendLog(AppointmentReminder $reminder, array $config): void
    {
        Log::info("[sms] reminder #{$reminder->id} → {$reminder->phone}"
            ." [from ".($config['sender_id'] ?: 'CLINIC')."]: {$reminder->body}");
    }

    protected function sendHttp(AppointmentReminder $reminder, array $config): void
    {
        if (blank($config['endpoint_url'])) {
            throw new \RuntimeException('No endpoint URL configured');
        }

        $response = Http::timeout(10)
            ->acceptJson()
            ->when($config['api_key'] !== '', fn ($h) => $h->withToken($config['api_key']))
            ->post($config['endpoint_url'], [
                'to' => $reminder->phone,
                'from' => $config['sender_id'] ?: 'CLINIC',
                'body' => $reminder->body,
            ]);

        if (! $response->successful()) {
            throw new \RuntimeException("Provider returned HTTP {$response->status()}");
        }
    }
}
