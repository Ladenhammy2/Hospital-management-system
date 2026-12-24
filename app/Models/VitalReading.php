<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B4.1 — one vitals capture session on a visit: who took it and when.
 *  The individual measurements hang off this row in vital_values. */
#[Fillable(['visit_id', 'flowsheet_id', 'taken_by', 'taken_at', 'note'])]
class VitalReading extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    protected function casts(): array
    {
        return ['taken_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(fn (VitalReading $m) => $m->created_by ??= Auth::id());
        static::updating(fn (VitalReading $m) => $m->updated_by = Auth::id());
    }

    /** B5.14 — the flowsheet this reading feeds, if any. */
    public function flowsheet(): BelongsTo
    {
        return $this->belongsTo(PatientFlowsheet::class, 'flowsheet_id');
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class);
    }

    public function takenBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'taken_by');
    }

    public function values(): HasMany
    {
        return $this->hasMany(VitalValue::class);
    }
}
