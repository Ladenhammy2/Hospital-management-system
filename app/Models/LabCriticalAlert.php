<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** B6.8 feed — a critical flag (C-4) raises one of these
 *  automatically at result entry; it stays open until acknowledged
 *  with a note — a critical value cannot be silently dismissed.
 *  The parameter/value/unit/flag columns are the D-8 snapshot of
 *  what was measured at raise time, so the alert still reads true
 *  after later draft edits to the value row. */
#[Fillable(['lab_result_value_id', 'lab_order_item_id', 'lab_test_parameter_id', 'parameter_name', 'result_value', 'unit_name', 'flag', 'occurrences', 'raised_at', 'acknowledged_by', 'acknowledged_at', 'ack_note'])]
class LabCriticalAlert extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory;

    protected function casts(): array
    {
        return [
            'raised_at' => 'datetime',
            'acknowledged_at' => 'datetime',
        ];
    }

    public function value(): BelongsTo
    {
        return $this->belongsTo(LabResultValue::class, 'lab_result_value_id');
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(LabOrderItem::class, 'lab_order_item_id');
    }

    /** The analyte that fired — the rollup dedupe key (the name
     *  snapshot stays for display). */
    public function parameter(): BelongsTo
    {
        return $this->belongsTo(LabTestParameter::class, 'lab_test_parameter_id');
    }

    public function acknowledgedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }

    public function isOpen(): bool
    {
        return $this->acknowledged_at === null;
    }
}
