<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** A9.18 — an insurance plan: a product under a sponsor (insurer).
 *  Plan defaults cascade onto member links that leave their own
 *  fields NULL (copay → coverage limit → category whitelist). */
class InsurancePlan extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id'];

    protected $casts = [
        'copay_pct' => 'decimal:2',
        'coverage_limit' => 'decimal:2',
        'covers_categories' => 'array',
        'active' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(fn (InsurancePlan $m) => $m->created_by ??= Auth::id());
        static::updating(fn (InsurancePlan $m) => $m->updated_by = Auth::id());
    }

    public function sponsor(): BelongsTo
    {
        return $this->belongsTo(Sponsor::class);
    }

    /** Facility restriction — empty = all facilities (I-2). */
    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'insurance_plan_branch', 'insurance_plan_id', 'branch_id');
    }

    /** In use = a member link carries the plan. */
    public function isInUse(): bool
    {
        return PatientSponsor::where('insurance_plan_id', $this->id)->exists();
    }
}
