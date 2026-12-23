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

/** B4.10 — the kit map: which consumables a procedure expects to use,
 *  and the expected quantity. `default_qty` prefills the complete
 *  dialog's materials block; `required` lines warn when confirmed
 *  with zero usage (they never block — the room's actuals rule). */
#[Fillable(['procedure_id', 'drug_id', 'default_qty', 'unit_label', 'required', 'billable', 'sort_order', 'active'])]
class ProcedureConsumable extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    protected function casts(): array
    {
        return [
            'default_qty' => 'decimal:3',
            'required' => 'boolean',
            'billable' => 'boolean',
            'active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (ProcedureConsumable $m) => $m->created_by ??= Auth::id());
        static::updating(fn (ProcedureConsumable $m) => $m->updated_by = Auth::id());
    }

    public function procedure(): BelongsTo
    {
        return $this->belongsTo(Procedure::class);
    }

    public function drug(): BelongsTo
    {
        return $this->belongsTo(Drug::class);
    }
}
