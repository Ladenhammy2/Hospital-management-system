<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/** B13.3 — One rostered shift: staff × date × A3.6 shift definition.
 *  Carries no tenant columns of its own — tenancy rides the parent
 *  roster. The `roster_tenant` global scope constrains every direct
 *  query through `whereHas('roster')`, which applies DutyRoster's
 *  company + branch scopes, so a bare DutyRosterShift query can never
 *  see another tenant's rows (S-1). */
class DutyRosterShift extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'shift_date' => 'date:Y-m-d',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope('roster_tenant', fn (Builder $q) => $q->whereHas('roster'));
        static::creating(fn (DutyRosterShift $m) => $m->created_by ??= Auth::id());
    }

    public function roster(): BelongsTo
    {
        return $this->belongsTo(DutyRoster::class, 'duty_roster_id');
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    public function shiftDefinition(): BelongsTo
    {
        return $this->belongsTo(ShiftDefinition::class);
    }
}
