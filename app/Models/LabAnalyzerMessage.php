<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/** B6.10 — one frame on an analyzer interface either way: the raw
 *  payload is kept for forensics, `status` is the mapping pipeline's
 *  read model (received → mapped | error; outbound → sent). Written
 *  by LabAnalyzerService — the V-13 ingest path — never by hand. */
#[Fillable(['analyzer_id', 'analyzer_name', 'direction', 'message_type', 'status', 'external_ref', 'summary', 'payload', 'error_detail', 'lab_result_id', 'integration_key_id', 'occurred_at', 'processed_at'])]
class LabAnalyzerMessage extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory;

    public const DIRECTIONS = ['inbound', 'outbound'];

    public const STATUSES = ['received', 'mapped', 'error', 'sent'];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (LabAnalyzerMessage $m) => $m->created_by ??= Auth::id());
        static::updating(fn (LabAnalyzerMessage $m) => $m->updated_by = Auth::id());
    }

    public function result(): BelongsTo
    {
        return $this->belongsTo(LabResult::class, 'lab_result_id');
    }

    /** A6.10 — the registry row this frame resolved to (null = an
     *  unknown instrument; `analyzer_name` keeps the raw string for
     *  forensics). */
    public function analyzer(): BelongsTo
    {
        return $this->belongsTo(LabAnalyzer::class, 'analyzer_id');
    }
}
