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

/** B2.5 — SMS reminder queue row. Rows are generated ahead of the
 *  appointment and sit `pending` until an SMS provider gateway is
 *  integrated; the unique (appointment, channel, scheduled_for)
 *  index keeps generation idempotent. */
#[Fillable([
    'appointment_id', 'channel', 'phone', 'body', 'status', 'scheduled_for',
    'sent_at', 'attempts', 'last_error',
])]
class AppointmentReminder extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['pending', 'sent', 'failed', 'skipped'];

    protected function casts(): array
    {
        return [
            'scheduled_for' => 'datetime',
            'sent_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (AppointmentReminder $m) => $m->created_by ??= Auth::id());
        static::updating(fn (AppointmentReminder $m) => $m->updated_by = Auth::id());
    }

    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }
}
