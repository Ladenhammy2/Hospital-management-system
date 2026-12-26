<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** V-13 outbound — the audit trail of monthly DHIS2 dataValueSet
 *  pushes (B14.10's payload, delivered by POST). One row per push —
 *  sent or failed, with the endpoint's import summary echoed back. */
class Dhis2Push extends Model
{
    use BelongsToCompany;

    protected $guarded = ['id', 'company_id'];

    protected $casts = [
        'import_summary' => 'array',
        'pushed_at' => 'datetime',
        'datavalues' => 'integer',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function pushedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pushed_by');
    }
}
