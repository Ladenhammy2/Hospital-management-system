<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/** B9.3 seed — a posted payment against an invoice. Exists already so
 *  pay-first dispensing can gate on invoice.status='paid'. Reversal is
 *  a status change with a mandatory reason, never a delete (D-7/U-2). */
#[Fillable(['invoice_id', 'cashier_shift_id', 'bank_account_id', 'receipt_number', 'amount', 'method', 'reference', 'client_ref', 'printed_count', 'status', 'reversed_reason', 'received_by', 'received_at'])]
class Payment extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory;

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public const STATUSES = ['posted', 'reversed'];
    public const METHODS = ['cash', 'mobile', 'card', 'bank'];
    /** Till-side collect methods — 'deposit' is only ever written by a
     *  deposit application (B9.11), never offered on the collect card. */
    public const ALL_METHODS = ['cash', 'mobile', 'card', 'bank', 'deposit'];

    /** Methods that must carry an external transaction reference. */
    public const REFERENCE_REQUIRED = ['mobile', 'card', 'bank'];

    /** Built-in display labels for the constant list — the A9.6
     *  settings page may rename them, never add to them. */
    public const METHOD_LABELS = [
        'cash' => 'Cash',
        'mobile' => 'Mobile money',
        'card' => 'Card',
        'bank' => 'Bank transfer',
    ];

    /** A9.6 — per-company method config read through the Setting table
     *  (key `billing.payment_methods`). Returns {method: {enabled,
     *  label, requires_reference}} — absent rows mean built-in
     *  defaults: enabled, stock label, REFERENCE_REQUIRED. Unknown keys
     *  in stored config are dropped — METHODS is the universe. */
    public static function methodConfig(?int $companyId = null): array
    {
        $stored = Setting::get('billing.payment_methods', [], $companyId);
        $config = [];

        foreach (static::METHODS as $method) {
            $row = is_array($stored[$method] ?? null) ? $stored[$method] : [];
            $config[$method] = [
                'enabled' => (bool) ($row['enabled'] ?? true),
                'label' => trim((string) ($row['label'] ?? '')) ?: static::METHOD_LABELS[$method],
                'requires_reference' => (bool) ($row['requires_reference']
                    ?? in_array($method, static::REFERENCE_REQUIRED, true)),
            ];
        }

        return $config;
    }

    /** A9.6 — the methods a till may collect/refund with right now. */
    public static function enabledMethods(?int $companyId = null): array
    {
        return array_keys(array_filter(static::methodConfig($companyId), fn ($m) => $m['enabled']));
    }

    /** A9.6 — methods currently flagged as needing a reference. */
    public static function referenceRequired(?int $companyId = null): array
    {
        return array_keys(array_filter(static::methodConfig($companyId), fn ($m) => $m['requires_reference']));
    }

    /** A9.6 — {value,label} options for method dropdowns. */
    public static function methodOptions(?int $companyId = null): array
    {
        return collect(static::methodConfig($companyId))
            ->filter(fn ($m) => $m['enabled'])
            ->map(fn ($m, $key) => ['value' => $key, 'label' => $m['label']])
            ->values()->all();
    }

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'received_at' => 'datetime',
            'printed_count' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (Payment $m) => $m->created_by ??= Auth::id());
        static::updating(fn (Payment $m) => $m->updated_by = Auth::id());
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(CashierShift::class, 'cashier_shift_id');
    }

    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }
}
