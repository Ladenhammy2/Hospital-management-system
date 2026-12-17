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

/** B4.4 — one treatment-room act on a visit: an injection given, a
 *  dressing applied, or a small procedure performed. `kind`
 *  discriminates which fields matter; summary() renders the
 *  one-line register entry. Append-only clinical data. */
#[Fillable([
    'visit_id', 'kind', 'drug', 'dose', 'route', 'site',
    'procedure_name', 'description', 'outcome', 'done_by', 'done_at',
])]
class NursingProcedure extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const KINDS = ['injection', 'dressing', 'procedure'];

    public const ROUTES = ['IM', 'IV', 'SC', 'ID', 'other'];

    protected function casts(): array
    {
        return ['done_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(fn (NursingProcedure $m) => $m->created_by ??= Auth::id());
        static::updating(fn (NursingProcedure $m) => $m->updated_by = Auth::id());
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class);
    }

    public function doneBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'done_by');
    }

    /** One-line register entry: "Ceftriaxone 1g IM — left deltoid",
     *  "Dressing — right forearm", "Nebulization — salbutamol 2.5mg". */
    public function summary(): string
    {
        return match ($this->kind) {
            'injection' => trim(collect([$this->drug, $this->dose, $this->route])
                    ->filter()->implode(' ')
                .($this->site ? " — {$this->site}" : '')),
            'dressing' => 'Dressing'.($this->site ? " — {$this->site}" : ''),
            default => $this->procedure_name ?? 'Procedure',
        };
    }
}
