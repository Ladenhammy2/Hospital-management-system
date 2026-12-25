<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A1.10 — letterhead furniture per document type. `forDoc()` is the
 *  read path used by every print controller: it returns null when the
 *  type has no configured row so print pages fall back to their
 *  built-in layout untouched. */
#[Fillable(['document_type', 'show_logo', 'header_line', 'footer_line', 'terms_text'])]
class PrintTemplate extends Model
{
    use BelongsToCompany, SoftDeletes;

    /** document_type => label — fixed catalogue, one row per type per
     *  company. Types here are the print surfaces that read templates. */
    public const DOC_TYPES = [
        'payment_receipt' => 'Payment receipt',
        'refund_receipt' => 'Refund receipt',
        'op_invoice' => 'OP invoice',
        'claim' => 'Insurance claim',
        'purchase_order' => 'Purchase order',
        'payslip' => 'Payslip',
        'expense_voucher' => 'Expense voucher',
        'supplier_return' => 'Supplier return',
    ];

    protected function casts(): array
    {
        return ['show_logo' => 'boolean'];
    }

    public static function forDoc(string $documentType): ?self
    {
        return static::where('document_type', $documentType)->first();
    }

    /** Serialized shape sent to print pages. */
    public function toDoc(): array
    {
        return [
            'show_logo' => $this->show_logo,
            'header_line' => $this->header_line,
            'footer_line' => $this->footer_line,
            'terms_text' => $this->terms_text,
        ];
    }
}
