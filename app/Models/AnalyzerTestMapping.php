<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A6.11 — analyzer × parameter → the machine's analyte code. The
 *  mapping row wins over the parameter's global `analyzer_code`;
 *  `unit_of_measure_id` declares the frame's unit when it differs
 *  from the parameter's display unit. */
class AnalyzerTestMapping extends Model
{
    protected $guarded = ['id'];

    public function analyzer(): BelongsTo
    {
        return $this->belongsTo(LabAnalyzer::class, 'lab_analyzer_id');
    }

    public function parameter(): BelongsTo
    {
        return $this->belongsTo(LabTestParameter::class, 'lab_test_parameter_id');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(UnitOfMeasure::class, 'unit_of_measure_id');
    }
}
