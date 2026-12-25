<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** A8.10 — sig templates: the instruction phrases the Rx composer
 *  offers ("after food", "at bedtime"). The picked text still
 *  snapshots onto prescription_items.sig — editing a template never
 *  rewrites a written script (D-8). */
class SigTemplate extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id'];

    protected $casts = ['active' => 'boolean', 'display_order' => 'integer'];

    protected static function booted(): void
    {
        static::creating(fn (SigTemplate $m) => $m->created_by ??= Auth::id());
        static::updating(fn (SigTemplate $m) => $m->updated_by = Auth::id());
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'sig_template_branch')->withTimestamps();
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

    /** In use = a written prescription line carries this text as its
     *  sig (name-matched — the snapshot is a string, not an FK). */
    public function isInUse(): bool
    {
        return PrescriptionItem::where('sig', $this->name)->exists();
    }
}
