<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['name', 'code', 'email', 'phone', 'address', 'is_active',
    'logo_path', 'registration_no', 'tagline', 'website', 'letterhead_footer'])]
class Company extends Model
{
    use HasFactory, SoftDeletes;

    /** Streamed logo URL — rides the shared `tenant.company` prop so every
     *  page (incl. print layouts) can render the letterhead without
     *  exposing the private-disk path (S-17). */
    protected $appends = ['logo_url'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function getLogoUrlAttribute(): ?string
    {
        return $this->logo_path ? url('/settings/hospital-profile/logo') : null;
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
