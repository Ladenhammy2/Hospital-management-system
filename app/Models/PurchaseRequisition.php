<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B10.1 — a store's ask for stock. Draft → submitted → approved →
 *  converted (into a PO); rejected ends the line, cancelled withdraws
 *  a draft/submitted ask. Z-4: the approver must differ from the
 *  requester (enforced in ProcurementService). */
class PurchaseRequisition extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['draft', 'submitted', 'approved', 'rejected', 'converted', 'cancelled'];

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected $casts = [
        'needed_by' => 'date',
        'approved_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(fn (PurchaseRequisition $m) => $m->created_by ??= Auth::id());
        static::updating(fn (PurchaseRequisition $m) => $m->updated_by = Auth::id());
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /** The intended supplier — mandatory on the manual form, absent on
     *  system-drafted rows (reorder alerts). A PO from this requisition
     *  must go to this supplier. */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseRequisitionItem::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class);
    }
}
