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

/** B5.5 — a chronic condition on the patient's permanent list
 *  (hypertension, diabetes, asthma…). `code` holds a free ICD string
 *  until B5.4 lands the A5.5 catalogue. active ↔ controlled is a
 *  live state (a controlled condition flares back to active);
 *  resolved is terminal (D-9). */
#[Fillable([
    'patient_id', 'name', 'code', 'diagnosed_on', 'status', 'note',
    'recorded_by', 'resolved_by', 'resolved_at', 'resolution_note',
])]
class PatientCondition extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['active', 'controlled', 'resolved'];

    public const TRANSITIONS = [
        'active' => ['controlled', 'resolved'],
        'controlled' => ['active', 'resolved'],
        'resolved' => [],
    ];

    protected function casts(): array
    {
        return [
            'diagnosed_on' => 'date',
            'resolved_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (PatientCondition $m) => $m->created_by ??= Auth::id());
        static::updating(fn (PatientCondition $m) => $m->updated_by = Auth::id());
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    /** The conditions the chart banner warns about — resolved ones
     *  stay in history, not on the warning rail. */
    public function scopeCurrent(Builder $query): Builder
    {
        return $query->whereIn('status', ['active', 'controlled']);
    }
}
