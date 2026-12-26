<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** A6.10 — the analyzer registry: branch-owned instruments. A frame's
 *  credential (`integration_key_id`) or the logged `analyzer_name`
 *  resolves here; QC records point at the same row. */
class LabAnalyzer extends Model
{
    use BelongsToBranch, BelongsToCompany, SoftDeletes;

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected $casts = ['active' => 'boolean'];

    protected static function booted(): void
    {
        static::creating(fn (LabAnalyzer $m) => $m->created_by ??= Auth::id());
        static::updating(fn (LabAnalyzer $m) => $m->updated_by = Auth::id());
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function integrationKey(): BelongsTo
    {
        return $this->belongsTo(IntegrationKey::class);
    }

    /** A6.11 — the machine's analyte codes per parameter. */
    public function mappings(): HasMany
    {
        return $this->hasMany(AnalyzerTestMapping::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(LabAnalyzerMessage::class, 'analyzer_id');
    }

    /** In use = frames/QC point at the instrument — deactivate. */
    public function isInUse(): bool
    {
        return $this->messages()->exists()
            || LabQcRecord::where('analyzer_id', $this->id)->exists();
    }
}
