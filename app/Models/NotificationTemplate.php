<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A1.8 — notification message templates. `KEYS` is the fixed
 *  catalogue: each key declares its channel and the merge fields the
 *  producer substitutes. `resolve()` reads the active company-scoped
 *  row; `render()` substitutes {{field}} tokens — unknown tokens are
 *  stripped so no raw braces ever reach a patient or supplier. */
#[Fillable(['template_key', 'channel', 'subject', 'body', 'is_active'])]
class NotificationTemplate extends Model
{
    use BelongsToCompany, SoftDeletes;

    /** template_key => [channel, label, subject?, fields[]] */
    public const KEYS = [
        'appointment.reminder' => [
            'channel' => 'sms',
            'label' => 'Appointment reminder (SMS)',
            'subject' => false,
            'fields' => ['patient_name', 'appointment_number', 'date', 'start_time', 'doctor_name', 'facility_name'],
        ],
        'po.email' => [
            'channel' => 'email',
            'label' => 'Purchase order email',
            'subject' => true,
            'fields' => ['po_number', 'company_name', 'supplier_name', 'expected_on', 'store_name'],
        ],
    ];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public static function resolve(string $key): ?self
    {
        return static::where('template_key', $key)->where('is_active', true)->first();
    }

    /** Substitute {{field}} tokens in `subject` or `body`. */
    public function render(array $fields, string $which = 'body'): string
    {
        $text = (string) ($this->{$which} ?? '');
        foreach ($fields as $k => $v) {
            $text = str_replace('{{'.$k.'}}', (string) $v, $text);
        }

        return trim((string) preg_replace('/\{\{[^}]*\}\}/', '', $text));
    }
}
