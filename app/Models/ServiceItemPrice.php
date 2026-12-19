<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** A9.4 — effective-dated service tariff (M-2), same convention as
 *  drug_prices: a new row starts `pending` and only becomes chargeable
 *  after a *different* user approves it (M-6/Z-4). Resolution picks the
 *  latest approved row with effective_from <= today; a patient-category
 *  row wins over generic (F-2). */
class ServiceItemPrice extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['pending', 'approved', 'superseded'];

    protected $guarded = ['id', 'company_id'];

    protected $casts = [
        'price' => 'decimal:2',
        'effective_from' => 'date',
        'approved_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(fn (ServiceItemPrice $m) => $m->created_by ??= Auth::id());
        static::updating(fn (ServiceItemPrice $m) => $m->updated_by = Auth::id());
    }

    public function serviceItem(): BelongsTo
    {
        return $this->belongsTo(ServiceItem::class);
    }

    public function patientCategory(): BelongsTo
    {
        return $this->belongsTo(PatientCategory::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** Resolve the chargeable price: category row first, then generic;
     *  latest approved effective_from <= $on. NULL = unresolved — the
     *  line still posts, flagged (the med/service never blocks). */
    public static function resolve(int $serviceItemId, ?int $patientCategoryId, $on = null): ?self
    {
        $on = $on ?: now();
        $base = fn () => static::where('service_item_id', $serviceItemId)
            ->where('status', 'approved')
            ->where('effective_from', '<=', $on)
            ->orderByDesc('effective_from')
            ->orderByDesc('id');

        if ($patientCategoryId) {
            $hit = $base()->where('patient_category_id', $patientCategoryId)->first();
            if ($hit) {
                return $hit;
            }
        }
        return $base()->whereNull('patient_category_id')->first();
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }
}
