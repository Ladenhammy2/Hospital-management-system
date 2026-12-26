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

/** B6.9 — one QC control run against a test/analyte: the expected
 *  band, the observed value, and the pass/fail verdict. Records are
 *  log entries — corrections void with a reason, never rewrite
 *  (D-7). */
#[Fillable(['lab_test_id', 'lab_test_parameter_id', 'performed_at', 'control_level', 'expected_low', 'expected_high', 'observed_value', 'passed', 'instrument_name', 'analyzer_id', 'notes', 'status', 'voided_by', 'voided_at', 'voided_reason'])]
class LabQcRecord extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    protected function casts(): array
    {
        return [
            'performed_at' => 'datetime',
            'voided_at' => 'datetime',
            'passed' => 'boolean',
            'expected_low' => 'decimal:4',
            'expected_high' => 'decimal:4',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (LabQcRecord $m) => $m->created_by ??= Auth::id());
        static::updating(fn (LabQcRecord $m) => $m->updated_by = Auth::id());
    }

    public function test(): BelongsTo
    {
        return $this->belongsTo(LabTest::class, 'lab_test_id');
    }

    public function parameter(): BelongsTo
    {
        return $this->belongsTo(LabTestParameter::class, 'lab_test_parameter_id');
    }

    /** A6.10 — the registry row this QC run rode (null keeps the
     *  free-text `instrument_name` as the fallback). */
    public function analyzer(): BelongsTo
    {
        return $this->belongsTo(LabAnalyzer::class, 'analyzer_id');
    }

    public function performedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function isVoided(): bool
    {
        return $this->status === 'voided';
    }
}
