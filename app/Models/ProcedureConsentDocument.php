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

/** B4.11 — the scanned consent form attached to a procedure line.
 *  The file itself lives on the private disk (never web-served);
 *  this row is its metadata — path, original name, mime and size as
 *  uploaded. Downloads go through a scoped route (S-7); rows
 *  soft-delete, the binary stays as retained evidence (D-7). */
#[Fillable(['procedure_order_item_id', 'path', 'original_name', 'mime', 'size_bytes', 'uploaded_by'])]
class ProcedureConsentDocument extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    protected $table = 'procedure_consent_documents';

    protected static function booted(): void
    {
        static::creating(fn (ProcedureConsentDocument $m) => $m->created_by ??= Auth::id());
        static::updating(fn (ProcedureConsentDocument $m) => $m->updated_by = Auth::id());
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(ProcedureOrderItem::class, 'procedure_order_item_id');
    }

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
