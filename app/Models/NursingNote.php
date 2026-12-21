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

/** B4.3 — one timestamped nursing note on a visit. The narrative is
 *  append-only: entries are never edited or deleted through the app
 *  (a correction is a new note), so the trail stays trustworthy. */
#[Fillable(['visit_id', 'author_id', 'category', 'note'])]
class NursingNote extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    /** Fixed vocabulary — keeps the timeline scannable and filterable
     *  instead of free-text tagging. */
    public const CATEGORIES = [
        'observation', 'patient_statement', 'intervention', 'handover', 'other',
    ];

    protected static function booted(): void
    {
        static::creating(fn (NursingNote $m) => $m->created_by ??= Auth::id());
        static::updating(fn (NursingNote $m) => $m->updated_by = Auth::id());
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}
