<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B5.5 — one allergy on the patient's permanent list. `active` is
 *  what drives the red banner + the C-2 check; `resolved` keeps the
 *  history (outgrown, ruled out, entered in error) — D-7, never
 *  deleted. Allergen comes from the A5.7 catalogue or the
 *  `other_allergen` free-text escape — exactly one carries a value. */
#[Fillable([
    'patient_id', 'allergen_id', 'other_allergen', 'reaction', 'severity_id',
    'noted_on', 'status', 'note', 'recorded_by', 'resolved_by', 'resolved_at',
    'resolution_note',
])]
class PatientAllergy extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['active', 'resolved'];

    /** D-9 — the only legal moves; resolved is terminal. */
    public const TRANSITIONS = [
        'active' => ['resolved'],
        'resolved' => [],
    ];

    protected function casts(): array
    {
        return [
            'noted_on' => 'date',
            'resolved_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (PatientAllergy $m) => $m->created_by ??= Auth::id());
        static::updating(fn (PatientAllergy $m) => $m->updated_by = Auth::id());
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function allergen(): BelongsTo
    {
        return $this->belongsTo(Allergen::class);
    }

    public function severity(): BelongsTo
    {
        return $this->belongsTo(ReactionSeverity::class, 'severity_id');
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', 'active');
    }

    /** What the banner/checker prints — catalogue name or the
     *  free-text escape. */
    public function allergenName(): string
    {
        return $this->allergen?->name ?? $this->other_allergen ?? '—';
    }

    /** Is this a DRUG allergy — the class the C-2 check fires on? */
    public function isDrugAllergy(): bool
    {
        return $this->allergen?->category === 'drug';
    }
}
