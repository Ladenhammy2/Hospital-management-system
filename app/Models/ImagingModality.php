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

/** A7.1 — imaging modalities (X-ray, ultrasound, CT, MRI…). `ionizing`
 *  marks the radiation classes — ordering one on a pregnant patient
 *  stamps the pregnancy flag on the order line. */
class ImagingModality extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id'];

    protected $casts = [
        'active' => 'boolean',
        'ionizing' => 'boolean',
        'display_order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(fn (ImagingModality $m) => $m->created_by ??= Auth::id());
        static::updating(fn (ImagingModality $m) => $m->updated_by = Auth::id());
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'imaging_modality_branch')->withTimestamps();
    }

    public function scopeForBranch(Builder $query, ?int $branchId): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereDoesntHave('facilities')
            ->when($branchId, fn (Builder $s) => $s->orWhereHas(
                'facilities', fn (Builder $f) => $f->where('branches.id', $branchId)
            ))
        );
    }

    public function imagingTests(): HasMany
    {
        return $this->hasMany(ImagingTest::class);
    }

    public function usageCount(): int
    {
        return $this->imagingTests()->count();
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }
}
