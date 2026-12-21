<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/** B6.5 — one measured answer on a result: the typed value
 *  (text/numeric/select), its unit snapshot, the C-4 flag resolved
 *  at entry, and `ref_range_used` — the D-8 snapshot of the range
 *  text applied, so a re-edited band never rewrites history.
 *  Soft-deleted only (D-7): a draft rewrite upserts in place and
 *  soft-drops removed parameters, so a raised critical alert keeps
 *  its target row — criticals cannot be silently dismissed (C-4). */
#[Fillable(['lab_result_id', 'lab_test_parameter_id', 'value', 'value_numeric', 'unit_name', 'flag', 'ref_range_used'])]
class LabResultValue extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    protected function casts(): array
    {
        return [
            'value_numeric' => 'decimal:4',
        ];
    }

    public function result(): BelongsTo
    {
        return $this->belongsTo(LabResult::class, 'lab_result_id');
    }

    public function parameter(): BelongsTo
    {
        return $this->belongsTo(LabTestParameter::class, 'lab_test_parameter_id');
    }

    /** The alert this value raised, if its flag was critical (C-4). */
    public function criticalAlert(): HasOne
    {
        return $this->hasOne(LabCriticalAlert::class, 'lab_result_value_id');
    }

    public function isCritical(): bool
    {
        return in_array($this->flag, ['critical_low', 'critical_high'], true);
    }

    public function isAbnormal(): bool
    {
        return $this->flag !== 'normal';
    }
}
