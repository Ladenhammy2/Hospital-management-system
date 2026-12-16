<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** B1.9 — append-only category-change history row. 'pending' rows wait
 *  for a B1.9.approve decision; 'applied' rows are the record of what
 *  actually moved the patient's patient_category_id. */
class PatientCategoryChange extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory;

    public const STATUSES = ['applied', 'pending', 'rejected'];

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected $casts = [
        'approved_at' => 'datetime',
    ];

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function fromCategory(): BelongsTo
    {
        return $this->belongsTo(PatientCategory::class, 'from_category_id');
    }

    public function toCategory(): BelongsTo
    {
        return $this->belongsTo(PatientCategory::class, 'to_category_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
