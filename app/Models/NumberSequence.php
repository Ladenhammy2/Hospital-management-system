<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** D-10 — one atomic counter row per document type per company.
 *  Callers MUST invoke next() inside a DB transaction so the row lock
 *  is held until the using record is written. */
class NumberSequence extends Model
{
    protected $guarded = ['id'];

    /** Defaults for document types created on first use (before the
     *  A1.9 Number Sequence Settings page configures them). */
    protected const TYPE_DEFAULTS = [
        'MRN' => ['prefix' => 'MRN-', 'pad_length' => 6],
        'APT' => ['prefix' => 'APT-', 'pad_length' => 6],
        'VIS' => ['prefix' => 'VIS-', 'pad_length' => 6],
        'REF' => ['prefix' => 'REF-', 'pad_length' => 6],
        'CERT' => ['prefix' => 'CERT-', 'pad_length' => 6],
        'FUP' => ['prefix' => 'FUP-', 'pad_length' => 6],
        'LAB' => ['prefix' => 'LAB-', 'pad_length' => 6],
        'DSP' => ['prefix' => 'DSP-', 'pad_length' => 6],
        'INV' => ['prefix' => 'INV-', 'pad_length' => 6],
        'RCP' => ['prefix' => 'RCP-', 'pad_length' => 6],
        'RFD' => ['prefix' => 'RFD-', 'pad_length' => 6],
        'SHF' => ['prefix' => 'SHF-', 'pad_length' => 6],
        'PRQ' => ['prefix' => 'PRQ-', 'pad_length' => 6],
        'PO' => ['prefix' => 'PO-', 'pad_length' => 6],
        'GRN' => ['prefix' => 'GRN-', 'pad_length' => 6],
        'SINV' => ['prefix' => 'SINV-', 'pad_length' => 6],
        'SPAY' => ['prefix' => 'SPAY-', 'pad_length' => 6],
        'RTS' => ['prefix' => 'RTS-', 'pad_length' => 6],
        'TRN' => ['prefix' => 'TRN-', 'pad_length' => 6],
        'IND' => ['prefix' => 'IND-', 'pad_length' => 6],
        'STK' => ['prefix' => 'STK-', 'pad_length' => 6],
        'CLM' => ['prefix' => 'CLM-', 'pad_length' => 6],
        'DEP' => ['prefix' => 'DEP-', 'pad_length' => 6],
        'PAU' => ['prefix' => 'PAU-', 'pad_length' => 6],
        'RMT' => ['prefix' => 'RMT-', 'pad_length' => 6],
        'JE' => ['prefix' => 'JE-', 'pad_length' => 6],
        'EXP' => ['prefix' => 'EXP-', 'pad_length' => 6],
        'PAY' => ['prefix' => 'PAY-', 'pad_length' => 6],
        'PSLIP' => ['prefix' => 'PSLIP-', 'pad_length' => 6],
    ];

    /**
     * Atomically allocate the next formatted number. The caller's
     * transaction holds the row lock — concurrent requests serialise
     * here instead of colliding on the same number.
     *
     * $defaults seeds prefix/pad_length on first use for types absent
     * from TYPE_DEFAULTS (e.g. master-code 'MC-*' sequences).
     */
    public static function next(int $companyId, string $documentType, array $defaults = []): string
    {
        $seq = static::query()->where('company_id', $companyId)
            ->where('document_type', $documentType)
            ->lockForUpdate()
            ->first();

        if (! $seq) {
            // First use creates the row — A1.9 can reconfigure it later.
            $seq = static::create([
                'company_id' => $companyId,
                'document_type' => $documentType,
                'next_number' => 1,
                ...(static::TYPE_DEFAULTS[$documentType] ?? $defaults),
            ]);
            $seq->refresh();
        }

        $number = $seq->next_number;
        $seq->increment('next_number');

        return $seq->prefix.str_pad((string) $number, $seq->pad_length, '0', STR_PAD_LEFT);
    }
}
