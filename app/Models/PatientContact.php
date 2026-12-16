<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B1.5 — next-of-kin / guardian / guarantor contact. A contact flagged
 *  is_primary is also written through to patients.nok_* so the patient
 *  row remains the single source for the primary next of kin. */
class PatientContact extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected $casts = [
        'is_primary' => 'boolean',
        'is_guardian' => 'boolean',
        'is_guarantor' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(fn (PatientContact $m) => $m->created_by ??= Auth::id());
        static::updating(fn (PatientContact $m) => $m->updated_by = Auth::id());
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function relationshipType(): BelongsTo
    {
        return $this->belongsTo(RelationshipType::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Flag labels for badges — primary / guardian / guarantor. */
    public function flags(): array
    {
        return array_values(array_filter([
            $this->is_primary ? 'Primary NOK' : null,
            $this->is_guardian ? 'Guardian' : null,
            $this->is_guarantor ? 'Guarantor' : null,
        ]));
    }
}
