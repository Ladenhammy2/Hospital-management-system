<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** B1.7 — document metadata row; the file lives on the private disk
 *  and is only ever served through the gated download route. */
class PatientDocument extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const TYPES = [
        'id_copy' => 'ID copy',
        'referral_letter' => 'Referral letter',
        'consent_form' => 'Consent form',
        'insurance_card' => 'Insurance card',
        'lab_result' => 'Lab result',
        'imaging' => 'Imaging / scan',
        'other' => 'Other',
    ];

    protected $guarded = ['id', 'company_id', 'branch_id'];

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->doc_type] ?? ucfirst(str_replace('_', ' ', (string) $this->doc_type));
    }
}
