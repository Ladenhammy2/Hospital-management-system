<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B5.3 — one SOAP note on an encounter. Lifecycle: draft → final.
 *  Drafts are editable only by their author (record ownership);
 *  final is immutable (C-5) — a correction is an addendum row, so
 *  the signed original is never touched. */
#[Fillable(['encounter_id', 'author_id', 'chief_complaint', 'examination', 'assessment', 'plan', 'status', 'signed_by', 'signed_at'])]
class ConsultationNote extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['draft', 'final'];

    public const FIELDS = ['chief_complaint', 'examination', 'assessment', 'plan'];

    protected function casts(): array
    {
        return ['signed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(fn (ConsultationNote $m) => $m->created_by ??= Auth::id());
        static::updating(fn (ConsultationNote $m) => $m->updated_by = Auth::id());
    }

    public function encounter(): BelongsTo
    {
        return $this->belongsTo(Encounter::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function signedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signed_by');
    }

    public function addenda(): HasMany
    {
        return $this->hasMany(ConsultationNoteAddendum::class);
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    public function isFinal(): bool
    {
        return $this->status === 'final';
    }
}
