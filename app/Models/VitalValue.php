<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** B4.1 — one measured vital inside a reading set. `value`/`value_2`
 *  carry systolic/diastolic for 'bp' kinds; `value_text` for text
 *  kinds. Child row — tenant scope rides the parent VitalReading. */
#[Fillable(['vital_reading_id', 'vital_sign_type_id', 'value', 'value_2', 'value_text'])]
class VitalValue extends Model
{
    use HasFactory;

    protected function casts(): array
    {
        return [
            'value' => 'float',
            'value_2' => 'float',
        ];
    }

    public function reading(): BelongsTo
    {
        return $this->belongsTo(VitalReading::class, 'vital_reading_id');
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(VitalSignType::class, 'vital_sign_type_id');
    }
}
