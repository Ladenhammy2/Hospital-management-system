<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A9.12 — Bank accounts master: company bank accounts mapped to asset
 *  GL accounts. Feeds B12.3 supplier payments and B12.4 expense entries. */
class BankAccount extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::creating(fn (BankAccount $m) => $m->created_by ??= Auth::id());
        static::updating(fn (BankAccount $m) => $m->updated_by = Auth::id());
    }

    public function glAccount(): BelongsTo
    {
        return $this->belongsTo(GlAccount::class, 'gl_account_id');
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'bank_account_branch')->withTimestamps();
    }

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
        if (Schema::hasTable('supplier_payments') && Schema::hasColumn('supplier_payments', 'bank_account_id') && DB::table('supplier_payments')->where('bank_account_id', $this->id)->exists()) {
            return true;
        }

        if (Schema::hasTable('expenses') && Schema::hasColumn('expenses', 'bank_account_id') && DB::table('expenses')->where('bank_account_id', $this->id)->exists()) {
            return true;
        }

        return false;
    }
}
