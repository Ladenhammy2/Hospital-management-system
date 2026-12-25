<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/** A8.15 — drug-drug interaction pairs keyed on GENERIC names (A8.4):
 *  the pair (warfarin × aspirin) holds for every brand of either.
 *  Rows are stored canonically — generic_a_id < generic_b_id — and
 *  `between()` accepts either order. severity minor is a soft note;
 *  moderate/major demand a C-2 override at signing. */
class DrugInteraction extends Model
{
    use BelongsToCompany, HasFactory;

    public const SEVERITIES = ['major', 'moderate', 'minor'];

    protected $guarded = ['id', 'company_id'];

    protected static function booted(): void
    {
        static::creating(fn (DrugInteraction $m) => $m->created_by ??= Auth::id());
        static::updating(fn (DrugInteraction $m) => $m->updated_by = Auth::id());
    }

    public function genericA(): BelongsTo
    {
        return $this->belongsTo(GenericName::class, 'generic_a_id');
    }

    public function genericB(): BelongsTo
    {
        return $this->belongsTo(GenericName::class, 'generic_b_id');
    }

    /** The pair row between two generics, either direction. */
    public static function between(int $a, int $b): ?self
    {
        [$lo, $hi] = $a < $b ? [$a, $b] : [$b, $a];

        return static::where('generic_a_id', $lo)->where('generic_b_id', $hi)->first();
    }

    /** All interaction partners of a generic — flat map
     *  other_generic_id => row. One query for the sign-time scan. */
    public static function partnersOf(array $genericIds): \Illuminate\Support\Collection
    {
        return static::query()
            ->where(fn ($q) => $q->whereIn('generic_a_id', $genericIds)->orWhereIn('generic_b_id', $genericIds))
            ->get();
    }

    /** Canonicalise a pair before writing — returns [a, b] a < b. */
    public static function canonical(int $a, int $b): array
    {
        return $a < $b ? [$a, $b] : [$b, $a];
    }
}
