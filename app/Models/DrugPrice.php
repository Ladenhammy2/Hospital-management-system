<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** A8.24 — effective-dated drug price (M-2). A new row starts `pending`
 *  and only becomes chargeable after a *different* user approves it
 *  (M-6/Z-4). Resolution picks the latest approved row with
 *  effective_from <= today; a patient-category row wins over generic. */
class DrugPrice extends Model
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
        static::creating(fn (DrugPrice $m) => $m->created_by ??= Auth::id());
        static::updating(fn (DrugPrice $m) => $m->updated_by = Auth::id());
    }

    public function drug(): BelongsTo
    {
        return $this->belongsTo(Drug::class);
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

    /** Resolve the chargeable price for a drug: category row first,
     *  then generic; latest approved effective_from <= $on. */
    public static function resolve(int $drugId, ?int $patientCategoryId, $on = null): ?self
    {
        $on = $on ?: now();
        $base = fn () => static::where('drug_id', $drugId)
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
