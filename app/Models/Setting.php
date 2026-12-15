<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

#[Fillable(['key', 'value', 'type', 'module', 'description', 'company_id'])]
class Setting extends Model
{
    /**
     * Read a setting: company override first, then global row, then the
     * config/security defaults, then the given default.
     */
    public static function get(string $key, mixed $default = null, ?int $companyId = null): mixed
    {
        if (! static::tableExists()) {
            return $default;
        }

        $companyId ??= \App\Support\TenantContext::companyId();

        $cached = Cache::rememberForever(static::cacheKey($key, $companyId), function () use ($key, $companyId) {
            $query = static::query()->where('key', $key)->orderByRaw('company_id is null');

            if ($companyId) {
                $query->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'));
            } else {
                $query->whereNull('company_id');
            }

            $row = $query->first();

            // Cache plain scalars — never the model (unserialize-safe).
            return $row ? ['v' => $row->value, 't' => $row->type] : false;
        });

        if (! $cached) {
            return $default;
        }

        return static::cast($cached['v'], $cached['t']);
    }

    public static function set(string $key, mixed $value, ?int $companyId = null, string $type = 'string', ?string $module = null): static
    {
        $row = static::updateOrCreate(
            ['key' => $key, 'company_id' => $companyId],
            [
                'value' => is_array($value) ? json_encode($value) : (string) $value,
                'type' => $type,
                'module' => $module ?? 'general',
                'updated_by' => auth()->id(),
            ]
        );

        Cache::forget(static::cacheKey($key, $companyId));

        return $row;
    }

    public static function forget(string $key, ?int $companyId = null): void
    {
        Cache::forget(static::cacheKey($key, $companyId));
    }

    protected static function cast(mixed $value, string $type): mixed
    {
        return match ($type) {
            'integer' => (int) $value,
            'decimal' => (float) $value,
            'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'json' => json_decode((string) $value, true),
            default => $value,
        };
    }

    protected static function cacheKey(string $key, ?int $companyId): string
    {
        return 'setting:'.($companyId ?? 0).':'.$key;
    }

    protected static function tableExists(): bool
    {
        return Cache::remember('settings_table_exists', 60, fn () => Schema::hasTable('settings'));
    }
}
