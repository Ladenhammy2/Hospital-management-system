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

/** B5.3 / C-5 — a correction appended to a finalised SOAP note.
 *  The signed original is never edited; each addendum carries its
 *  own author and timestamp so the trail shows who changed what. */
#[Fillable(['consultation_note_id', 'author_id', 'note'])]
class ConsultationNoteAddendum extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    protected $table = 'consultation_note_addenda';

    protected static function booted(): void
    {
        static::creating(fn (ConsultationNoteAddendum $m) => $m->created_by ??= Auth::id());
        static::updating(fn (ConsultationNoteAddendum $m) => $m->updated_by = Auth::id());
    }

    public function note(): BelongsTo
    {
        return $this->belongsTo(ConsultationNote::class, 'consultation_note_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}
