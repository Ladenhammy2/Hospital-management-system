<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One indent line per drug; `qty_issued` rolls up at each issue. */
class DepartmentIndentItem extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'qty_requested' => 'decimal:3',
            'qty_issued' => 'decimal:3',
        ];
    }

    public function indent(): BelongsTo
    {
        return $this->belongsTo(DepartmentIndent::class, 'department_indent_id');
    }

    public function drug(): BelongsTo
    {
        return $this->belongsTo(Drug::class);
    }

    public function openQty(): float
    {
        return max(0.0, (float) $this->qty_requested - (float) $this->qty_issued);
    }
}
