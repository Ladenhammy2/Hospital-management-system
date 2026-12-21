<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B5.4 — one diagnosis on an encounter's working list. Catalogue
 *  code (ICD) or `other_diagnosis` free-text — one required. A wrong
 *  entry is withdrawn (stamped who/when/why), never edited in place
 *  into a different disease and never deleted (D-7). */
#[Fillable(['encounter_id', 'diagnosis_code_id', 'other_diagnosis', 'type', 'rank', 'notes', 'notifiable', 'status', 'entered_by', 'withdrawn_by', 'withdrawn_at', 'withdrawn_reason'])]
class Diagnosis extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const TYPES = ['primary', 'provisional', 'differential'];

    public const STATUSES = ['active', 'withdrawn'];

    protected function casts(): array
    {
        return [
            'notifiable' => 'boolean',
            'withdrawn_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (Diagnosis $m) => $m->created_by ??= Auth::id());
        static::updating(fn (Diagnosis $m) => $m->updated_by = Auth::id());
    }

    public function encounter(): BelongsTo
    {
        return $this->belongsTo(Encounter::class);
    }

    public function code(): BelongsTo
    {
        return $this->belongsTo(DiagnosisCode::class, 'diagnosis_code_id');
    }

    public function enteredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'entered_by');
    }

    public function withdrawnBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'withdrawn_by');
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /** The display label — 'J06.9 — Upper respiratory infection' or
     *  the free-text the doctor typed. */
    public function label(): string
    {
        return $this->code
            ? "{$this->code->code} — {$this->code->name}"
            : $this->other_diagnosis;
    }
}
