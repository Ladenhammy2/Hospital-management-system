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

/** B5.6 — one structured dose line (C-3): amount + unit + frequency +
 *  duration + quantity + route — never a free-text dose. The stamped
 *  flags (allergy_conflict / pregnancy_flag / unchecked) are what
 *  signing enforces overrides for; `override_reason` records the C-2
 *  reasoned override permanently. */
#[Fillable(['prescription_id', 'drug_id', 'other_drug', 'dose_amount', 'dose_unit', 'frequency_id', 'duration_days', 'quantity', 'quantity_unit', 'route_id', 'sig', 'diagnosis_id', 'allergy_conflict', 'pregnancy_flag', 'unchecked', 'interaction_flag', 'interaction_note', 'contraindication_flag', 'contraindication_note', 'override_reason'])]
class PrescriptionItem extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const DOSE_UNITS = ['mg', 'g', 'mcg', 'ml', 'IU', 'unit', 'tab', 'cap', 'puff', 'drop'];

    public const QUANTITY_UNITS = ['tab', 'cap', 'ml', 'vial', 'amp', 'tube', 'sachet', 'bottle', 'patch', 'puff', 'unit'];

    protected function casts(): array
    {
        return [
            'allergy_conflict' => 'boolean',
            'pregnancy_flag' => 'boolean',
            'unchecked' => 'boolean',
            'interaction_flag' => 'boolean',
            'contraindication_flag' => 'boolean',
            'dose_amount' => 'decimal:2',
            'quantity' => 'decimal:2',
            'duration_days' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (PrescriptionItem $m) => $m->created_by ??= Auth::id());
        static::updating(fn (PrescriptionItem $m) => $m->updated_by = Auth::id());
    }

    public function prescription(): BelongsTo
    {
        return $this->belongsTo(Prescription::class);
    }

    public function drug(): BelongsTo
    {
        return $this->belongsTo(Drug::class);
    }

    public function frequency(): BelongsTo
    {
        return $this->belongsTo(Frequency::class);
    }

    public function route(): BelongsTo
    {
        return $this->belongsTo(AdministrationRoute::class, 'route_id');
    }

    public function diagnosis(): BelongsTo
    {
        return $this->belongsTo(Diagnosis::class);
    }

    /** Drug label — 'Amoxicillin 250mg cap' or the typed free-text. */
    public function drugLabel(): string
    {
        return $this->drug ? $this->drug->label() : $this->other_drug;
    }

    /** The readable dose line — '500 mg PO BID × 5 days · qty 30 tab'. */
    public function doseLine(): string
    {
        $amount = rtrim(rtrim((string) $this->dose_amount, '0'), '.');
        $qty = rtrim(rtrim((string) $this->quantity, '0'), '.');

        return "{$amount} {$this->dose_unit}"
            .($this->route ? ' '.$this->route->code : '')
            .($this->frequency ? ' '.$this->frequency->code : '')
            ." × {$this->duration_days} day(s) · qty {$qty} {$this->quantity_unit}"
            .($this->sig ? " · {$this->sig}" : '');
    }

    /** Any stamped safety flag → signing demands an override reason. */
    public function needsOverride(): bool
    {
        return $this->allergy_conflict || $this->pregnancy_flag || $this->unchecked
            || $this->interaction_flag || $this->contraindication_flag;
    }

    /** The flag labels for the sign dialog / audit reason. */
    public function flagLabels(): array
    {
        return collect([
            $this->allergy_conflict ? 'ALLERGY CONFLICT' : null,
            $this->pregnancy_flag ? 'pregnancy caution' : null,
            $this->unchecked ? 'unchecked (unlisted)' : null,
            $this->interaction_flag ? "interaction: {$this->interaction_note}" : null,
            $this->contraindication_flag ? "contraindicated: {$this->contraindication_note}" : null,
        ])->filter()->all();
    }
}
