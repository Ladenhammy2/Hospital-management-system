<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B12.1 — Double-entry General Ledger voucher (JE-* sequence).
 *  Immutable once posted (F-1); corrections are via reversal entries. */
class JournalEntry extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['draft', 'posted', 'voided'];

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'entry_date' => 'date:Y-m-d',
            'posted_at' => 'datetime',
            'exchange_rate' => 'decimal:6',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (JournalEntry $m) => $m->created_by ??= Auth::id());
        static::updating(fn (JournalEntry $m) => $m->updated_by = Auth::id());
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class)->orderBy('display_order')->orderBy('id');
    }

    public function fiscalPeriod(): BelongsTo
    {
        return $this->belongsTo(FiscalPeriod::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function postedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reverses(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'reverses_id');
    }

    public function reversedBy(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'reversed_by_id');
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    public function isPosted(): bool
    {
        return $this->status === 'posted';
    }

    public function isVoided(): bool
    {
        return $this->status === 'voided';
    }

    public function totalDebit(): float
    {
        return (float) $this->lines->sum('debit');
    }

    public function totalCredit(): float
    {
        return (float) $this->lines->sum('credit');
    }
}
