<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'code', 'name', 'description', 'department_type', 'serves_opd', 'serves_ipd',
    'parent_id', 'head_staff_id', 'cost_center_id', 'phone_extension',
    'location', 'display_order', 'active',
])]
class Department extends Model
{
    use BelongsToBranch, BelongsToCompany;

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'parent_id');
    }

    protected function casts(): array
    {
        return [
            'serves_opd' => 'boolean',
            'serves_ipd' => 'boolean',
            'active' => 'boolean',
        ];
    }
}
