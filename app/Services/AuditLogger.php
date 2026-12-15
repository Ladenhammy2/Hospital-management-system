<?php

namespace App\Services;

use App\Models\AuditEntry;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Request;

/**
 * A1.7 — immutable, hash-chained audit writer.
 * Every entry carries SHA-256(prev_hash + canonical payload), so any
 * tampering with history breaks the chain and is detectable by verify().
 * Passwords/secrets are scrubbed before persisting.
 */
class AuditLogger
{
    protected const GENESIS_HASH = '0';

    /** Keys that must never be written to the audit trail. */
    protected const SCRUB_KEYS = 'password|secret|token|key|mfa|remember';

    /**
     * Keys that merely LOOK like secrets — password-policy settings are
     * configuration values, not credentials, and their diffs must be
     * auditable (U-2). Checked before SCRUB_KEYS.
     */
    protected const SAFE_KEYS = 'password_min_length|password_history|password_expiry_days|password_require_|password_check_breached|lockout_minutes|max_failed_attempts';

    /**
     * @param  array<string,mixed>  $old
     * @param  array<string,mixed>  $new
     */
    public static function record(
        string $action,
        ?Model $record = null,
        array $old = [],
        array $new = [],
        ?string $reason = null,
        ?string $module = null,
        ?string $pageKey = null,
        ?User $user = null,
    ): AuditEntry {
        $user ??= Auth::user();

        return DB::transaction(function () use ($action, $record, $old, $new, $reason, $module, $pageKey, $user) {
            // Lock the chain tail so concurrent writes serialise correctly.
            $last = AuditEntry::query()->orderByDesc('id')->lockForUpdate()->first();
            $prevHash = $last?->entry_hash ?? str_repeat(static::GENESIS_HASH, 64);

            $payload = [
                'company_id' => TenantContext::companyId() ?? $user?->company_id,
                'branch_id' => TenantContext::branchId() ?? $user?->branch_id,
                'user_id' => $user?->id,
                'module' => $module ?? 'system',
                'page_key' => $pageKey,
                'action' => $action,
                'record_type' => $record ? $record::class : null,
                'record_id' => $record?->getKey(),
                'old_values' => static::scrub($old) ?: null,
                'new_values' => static::scrub($new) ?: null,
                'reason' => $reason,
                'ip' => Request::ip(),
                'user_agent' => substr((string) Request::userAgent(), 0, 255),
                'created_at' => now(),
            ];

            $payload['prev_hash'] = $prevHash;
            $payload['entry_hash'] = hash('sha256', $prevHash.json_encode(static::canonical($payload)));

            return AuditEntry::create($payload);
        });
    }

    /** Convenience: log a permission denial (seen in audit + alert). */
    public static function denied(string $pageKey, string $capability, ?User $user = null): AuditEntry
    {
        return static::record(
            action: 'denied',
            module: 'security',
            pageKey: $pageKey,
            new: ['capability' => $capability],
            user: $user,
        );
    }

    /**
     * Walk the hash chain and return the first broken entry id (or null).
     * Run from a scheduled job / admin action to detect tampering.
     */
    public static function verifyChain(): ?int
    {
        $prevHash = str_repeat(static::GENESIS_HASH, 64);

        foreach (AuditEntry::query()->orderBy('id')->cursor() as $entry) {
            $payload = $entry->only([
                'company_id', 'branch_id', 'user_id', 'module', 'page_key', 'action',
                'record_type', 'record_id', 'old_values', 'new_values', 'reason',
                'ip', 'user_agent', 'created_at', 'prev_hash',
            ]);

            if ($entry->prev_hash !== $prevHash
                || $entry->entry_hash !== hash('sha256', $prevHash.json_encode(static::canonical($payload)))) {
                SecurityAlerts::raise('audit_tamper', 'critical', 'Audit hash chain broken at entry #'.$entry->id, ['entry_id' => $entry->id]);

                return $entry->id;
            }

            $prevHash = $entry->entry_hash;
        }

        return null;
    }

    /** @param array<string,mixed> $values */
    protected static function scrub(array $values): array
    {
        $clean = [];

        foreach ($values as $key => $value) {
            if (preg_match('/'.static::SAFE_KEYS.'/i', (string) $key)) {
                $clean[$key] = $value;
            } elseif (preg_match('/'.static::SCRUB_KEYS.'/i', (string) $key)) {
                $clean[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $clean[$key] = static::scrub($value);
            } else {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }

    /** Deterministic payload for hashing — sorted keys, normalised types. */
    protected static function canonical(array $payload): array
    {
        $normalized = collect($payload)->map(
            fn ($v) => $v instanceof \Carbon\CarbonInterface ? $v->format('Y-m-d H:i:s') : $v
        )->all();

        ksort($normalized);

        return $normalized;
    }
}
