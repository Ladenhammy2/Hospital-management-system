<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** A5.5 — ICD-10 diagnosis catalogue. `notifiable` is the C-7 flag:
 *  a code marked notifiable stamps every diagnosis made against it
 *  so the surveillance feed can read flagged rows without joining
 *  back through the catalogue. */
class DiagnosisCode extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id'];

    protected $casts = [
        'active' => 'boolean',
        'notifiable' => 'boolean',
        'display_order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(fn (DiagnosisCode $m) => $m->created_by ??= Auth::id());
        static::updating(fn (DiagnosisCode $m) => $m->updated_by = Auth::id());
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'diagnosis_code_branch')->withTimestamps();
    }

    /** Standard master forBranch contract (S-7): unrestricted rows
     *  + rows granted to the facility. */
    public function scopeForBranch(Builder $query, ?int $branchId): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereDoesntHave('facilities')
            ->when($branchId, fn (Builder $s) => $s->orWhereHas(
                'facilities', fn (Builder $f) => $f->where('branches.id', $branchId)
            ))
        );
    }

    public function diagnoses(): HasMany
    {
        return $this->hasMany(Diagnosis::class);
    }

    /** Delete guard — a code on any encounter stays (D-7). */
    public function usageCount(): int
    {
        return $this->diagnoses()->count();
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }
}
