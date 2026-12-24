<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A9.13 — Chart of accounts master: assets, liabilities, equity,
 *  revenue, and expenses. Standard master shape; normal debit/credit side
 *  derives from account type. Seeded system accounts protect core posting maps. */
class GlAccount extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    public const TYPES = ['asset', 'liability', 'equity', 'revenue', 'expense'];

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'is_system' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (GlAccount $m) => $m->created_by ??= Auth::id());
        static::updating(fn (GlAccount $m) => $m->updated_by = Auth::id());
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(GlAccount::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(GlAccount::class, 'parent_id');
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'gl_account_branch')->withTimestamps();
    }

    /** Normal balance side: asset & expense are debits; liability, equity, revenue are credits. */
    public function normalSide(): string
    {
        return in_array($this->type, ['asset', 'expense'], true) ? 'debit' : 'credit';
    }

    /** Dropdown feeds: unrestricted rows + rows granted to the facility. */
    public function scopeForBranch(Builder $query, ?int $branchId): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereDoesntHave('facilities')
            ->when($branchId, fn (Builder $s) => $s->orWhereHas(
                'facilities', fn (Builder $f) => $f->where('branches.id', $branchId)
            ))
        );
    }

    public function isInUse(): bool
    {
        if ($this->is_system || $this->children()->exists()) {
            return true;
        }

        if (Schema::hasTable('journal_lines') && DB::table('journal_lines')->where('gl_account_id', $this->id)->exists()) {
            return true;
        }

        if (DB::table('expense_categories')->where('gl_account_id', $this->id)->exists()) {
            return true;
        }

        if (DB::table('bank_accounts')->where('gl_account_id', $this->id)->exists()) {
            return true;
        }

        return false;
    }
}
