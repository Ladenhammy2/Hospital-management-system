<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** B3.x — per-facility, per-service-point daily token counter.
 *  Callers lock the row (lockForUpdate) inside the write transaction
 *  then increment — the unique key makes the day's first issuance
 *  create the single counter row; concurrent check-ins serialise on
 *  it instead of colliding on the same token number. */
class QueueCounter extends Model
{
    use BelongsToBranch, BelongsToCompany;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['queue_date' => 'date'];
    }
}
