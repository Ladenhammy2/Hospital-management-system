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

/** A5.17 — the certificate boilerplate a B5.11 document is drafted
 *  from. The issued certificate copies title + body out of the
 *  template, so editing the master never rewrites issued paperwork. */
class CertificateTemplate extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    public const TYPES = ['sick_leave', 'fitness', 'attendance', 'other'];

    protected $guarded = ['id', 'company_id'];

    protected $casts = [
        'active' => 'boolean',
        'display_order' => 'integer',
        'default_days' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(fn (CertificateTemplate $m) => $m->created_by ??= Auth::id());
        static::updating(fn (CertificateTemplate $m) => $m->updated_by = Auth::id());
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'certificate_template_branch')->withTimestamps();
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

    public function certificates(): HasMany
    {
        return $this->hasMany(MedicalCertificate::class);
    }

    public function usageCount(): int
    {
        return $this->certificates()->count();
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }
}
