<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B5.14 — a grouping frame over vital readings: growth / ANC /
 *  chronic. One ACTIVE flowsheet per patient+kind (service-enforced
 *  under a row lock — MySQL has no partial indexes). `meta` carries
 *  the kind's anchors: ANC keeps lmp/edd (+gravida/para), chronic
 *  may link a diagnosis. Readings join via `vital_readings.
 *  flowsheet_id` — the flowsheet stores no measurements itself. */
class PatientFlowsheet extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id', 'branch_id'];

    public const KINDS = ['growth', 'anc', 'chronic'];
    public const STATUSES = ['active', 'closed'];

    protected $casts = [
        'meta' => 'array',
        'opened_at' => 'datetime',
        'closed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(fn (PatientFlowsheet $m) => $m->created_by ??= Auth::id());
        static::updating(fn (PatientFlowsheet $m) => $m->updated_by = Auth::id());
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function readings(): HasMany
    {
        return $this->hasMany(VitalReading::class, 'flowsheet_id');
    }

    public function openedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }
}
