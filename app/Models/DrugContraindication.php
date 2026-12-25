<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/** A8.16 — generic × condition contraindications: the generic must not
 *  be given when the patient carries a matching current condition.
 *  `condition` substring-matches patient_conditions.name, `code`
 *  prefix-matches patient_conditions.code (ICD) — at least one. */
class DrugContraindication extends Model
{
    use BelongsToCompany, HasFactory;

    public const SEVERITIES = ['major', 'moderate', 'minor'];

    protected $guarded = ['id', 'company_id'];

    protected static function booted(): void
    {
        static::creating(fn (DrugContraindication $m) => $m->created_by ??= Auth::id());
        static::updating(fn (DrugContraindication $m) => $m->updated_by = Auth::id());
    }

    public function generic(): BelongsTo
    {
        return $this->belongsTo(GenericName::class, 'generic_name_id');
    }

    /** Does this row match the given patient condition? */
    public function matches(PatientCondition $c): bool
    {
        if ($this->condition !== null && $this->condition !== ''
            && str_contains(mb_strtolower((string) $c->name), mb_strtolower($this->condition))) {
            return true;
        }

        return $this->code !== null && $this->code !== ''
            && str_starts_with(mb_strtoupper((string) $c->code), mb_strtoupper($this->code));
    }
}
