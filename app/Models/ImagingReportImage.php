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

/** B7.4 — an image attached to a report. The binary lives on the
 *  `imaging` disk (outside the web root); this row is its metadata —
 *  path, original name, mime and size as uploaded. Downloads always
 *  go through a scoped route (S-4); rows soft-delete (D-7). */
#[Fillable(['imaging_report_id', 'path', 'original_name', 'mime', 'size_bytes', 'uploaded_by'])]
class ImagingReportImage extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    protected static function booted(): void
    {
        static::creating(fn (ImagingReportImage $m) => $m->created_by ??= Auth::id());
        static::updating(fn (ImagingReportImage $m) => $m->updated_by = Auth::id());
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(ImagingReport::class, 'imaging_report_id');
    }

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
