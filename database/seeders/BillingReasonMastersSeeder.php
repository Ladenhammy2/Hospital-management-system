<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\DiscountType;
use App\Models\RefundReason;
use App\Models\WaiverReason;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Seeds the three billing reason masters (A9.9 / A9.10 / A9.16) with
 *  the standard healthcare-facility reason set. Names snapshot onto
 *  invoice_discounts / refunds rows (D-8), so the wording here is what
 *  financial reports will carry. Idempotent — keyed on (company, code)
 *  so re-runs update descriptions without duplicating rows. Rows with
 *  no facilities attached are visible to every branch (blank = all).
 *
 *  Waiver requires_approval: concessions (money forgiven on a VALID
 *  charge) keep the Z-4 second approver; corrections (the charge was
 *  never valid) may not need one — the flag is policy documentation,
 *  today's flow approves everything anyway. */
class BillingReasonMastersSeeder extends Seeder
{
    /** [code, name, description] */
    private const DISCOUNT_TYPES = [
        ['staff', 'Staff', 'Employees of this facility — HR-verified concession under the staff benefit policy.'],
        ['staff-dep', 'Staff dependant', 'Registered dependants of employees covered by the staff benefit scheme.'],
        ['senior', 'Senior citizen', 'Elderly patients per facility policy age band; proof of age required.'],
        ['pwd', 'Person with disability', 'Registered PWD concession under the facility disability policy.'],
        ['student', 'Student', 'Full-time students presenting a valid student ID.'],
        ['child', 'Child / paediatric', 'Concession for children within the policy age band (e.g. under 5 or under 12).'],
        ['member', 'Member / loyalty scheme', 'Active membership cardholder under a loyalty or welfare programme.'],
        ['corporate', 'Corporate / employer scheme', 'Patients covered by a contracted employer under the negotiated terms.'],
        ['insurer', 'Insurance scheme', 'Negotiated concession under an insurance or managed-care scheme tariff.'],
        ['govt-scheme', 'Government programme', 'Patients on a government-subsidised or publicly funded programme.'],
        ['camp', 'Outreach / medical camp', 'Patients seen through medical camps and community outreach days.'],
        ['promo', 'Promotional / seasonal', 'Time-boxed marketing campaign concession approved by management.'],
        ['package', 'Package / bundled service', 'Discount built into a bundled procedure or wellness package.'],
        ['hardship', 'Financial hardship (partial)', 'Means-tested partial concession assessed by the medical social worker.'],
        ['goodwill', 'Goodwill / service recovery', 'Concession for a service failure or a resolved patient complaint.'],
        ['courtesy', 'Professional courtesy', 'Clinicians, partner institutions, and professional referral cases.'],
        ['clergy', 'Clergy / religious worker', 'Concession for religious workers per facility policy.'],
        ['cash', 'Prompt / upfront payment', 'Concession for full settlement at the point of sale where policy allows.'],
        ['correction', 'Price correction', 'Discount correcting a tariff, item, or quantity billed in error.'],
    ];

    /** [code, name, description, requires_approval] */
    private const WAIVER_REASONS = [
        ['indigent', 'Indigent / charity care', 'Patient cannot pay — means-tested and assessed by social services.', true],
        ['hardship', 'Medical hardship', 'Catastrophic bill relative to income even where not formally indigent.', true],
        ['staff-exempt', 'Staff exemption', 'Full waiver granted as an employee benefit.', true],
        ['staff-dep-exempt', 'Staff dependant exemption', 'Full waiver for registered staff dependants under the benefit scheme.', true],
        ['deceased', 'Deceased patient', 'Compassionate write-off — destitute or no recoverable estate.', true],
        ['clinical', 'Clinical write-off', 'Care not delivered to standard; complaint resolved by waiving the charge.', true],
        ['disaster', 'Disaster / emergency relief', 'Victims of disasters, mass casualty, or declared emergencies.', true],
        ['govt-directive', 'Government directive', 'Waiver mandated by a Ministry of Health or government order.', true],
        ['court', 'Court / legal order', 'Waiver directed by a court or other binding authority.', true],
        ['research', 'Research participant', 'Protocol-covered care under an approved research study.', true],
        ['detainee', 'Prisoner / detainee', 'State-responsibility patient where the state does not settle.', true],
        ['abandoned', 'Abandoned / unidentified patient', 'No next of kin and no payer could be found.', true],
        ['donor', 'Charity / donor fund', 'Covered by a designated charity or donor fund.', true],
        ['exgratia', 'Board-approved ex gratia', 'Management or board discretionary waiver outside the listed categories.', true],
        ['small-balance', 'Small balance write-off', 'Residual balance uneconomical to collect, within the policy cap.', true],
        ['billing-error', 'Billing error', 'Charge raised in error — the bill was never valid; a correction, not a concession.', false],
        ['duplicate', 'Duplicate charge', 'The same service billed twice; the duplicate line is voided.', false],
        ['not-rendered', 'Service not rendered', 'Billed but cancelled or never performed.', false],
    ];

    /** [code, name, description] */
    private const REFUND_REASONS = [
        ['overpayment', 'Overpayment', 'Payer paid more than the final charge, including an estimate exceeding the actual bill.'],
        ['duplicate-payment', 'Duplicate payment', 'The same bill settled twice — by the patient, the payer, or both.'],
        ['service-not-rendered', 'Service not rendered', 'Prepaid service cancelled or never performed.'],
        ['cancelled-appointment', 'Cancelled appointment / procedure', 'Prepayment returned when the visit or procedure is cancelled.'],
        ['returned-goods', 'Returned medication / items', 'Pharmacy or item returns accepted back into stock.'],
        ['billing-error', 'Billing error / overcharge', 'Wrong tariff, item, or quantity billed and already paid.'],
        ['insurer-settled', 'Sponsor / insurer settled afterwards', 'Patient paid up front; the sponsor claim then covered the bill — patient share refunded.'],
        ['credit-balance', 'Credit balance payout', 'Residual account credit disbursed to the payer.'],
        ['deposit-refund', 'Deposit / advance refund', 'Unused admission or service deposit returned on discharge.'],
        ['copay-error', 'Copay / excess collected', 'Collected more than the required copay or patient share.'],
        ['plan-change', 'Treatment plan changed', 'Prepaid items no longer required under the revised treatment plan.'],
        ['transfer-out', 'Patient transferred / referred out', 'Prepaid services to be received at another facility.'],
        ['dama', 'Discharge against medical advice', 'Unused advance balance returned when the patient leaves against advice.'],
        ['deceased-refund', 'Deceased patient', 'Unused advance balance returned to next of kin or the estate.'],
        ['tariff-correction', 'Rate / tariff correction', 'Bill repriced to a lower tariff after payment; the difference is refunded.'],
        ['unused-package', 'Unutilised package', 'Prepaid package or treatment course partially unused.'],
    ];

    public function run(): void
    {
        $companyIds = Company::where('code', 'HQ')->pluck('id');
        if ($companyIds->isEmpty()) {
            $companyIds = Company::pluck('id');
        }

        foreach ($companyIds as $companyId) {
            DB::transaction(function () use ($companyId) {
                foreach (self::DISCOUNT_TYPES as $i => [$code, $name, $desc]) {
                    $this->upsert(DiscountType::class, $companyId, $code, [
                        'name' => $name,
                        'description' => $desc,
                        'display_order' => $i + 1,
                        'active' => true,
                    ]);
                }

                foreach (self::WAIVER_REASONS as $i => [$code, $name, $desc, $approval]) {
                    $this->upsert(WaiverReason::class, $companyId, $code, [
                        'name' => $name,
                        'description' => $desc,
                        'requires_approval' => $approval,
                        'display_order' => $i + 1,
                        'active' => true,
                    ]);
                }

                foreach (self::REFUND_REASONS as $i => [$code, $name, $desc]) {
                    $this->upsert(RefundReason::class, $companyId, $code, [
                        'name' => $name,
                        'description' => $desc,
                        'display_order' => $i + 1,
                        'active' => true,
                    ]);
                }
            });
        }

        $this->command?->info(sprintf(
            'Billing reason masters seeded for %d compan%s — %d discount types, %d waiver reasons, %d refund reasons.',
            $companyIds->count(),
            $companyIds->count() === 1 ? 'y' : 'ies',
            count(self::DISCOUNT_TYPES),
            count(self::WAIVER_REASONS),
            count(self::REFUND_REASONS),
        ));
    }

    /** company_id is guarded on the models — forceFill after firstOrNew. */
    private function upsert(string $model, int $companyId, string $code, array $attrs): void
    {
        $row = $model::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('code', $code)
            ->first() ?? $model::withoutGlobalScopes()->make();

        $row->forceFill(array_merge($attrs, [
            'company_id' => $companyId,
            'code' => $code,
        ]));
        $row->save();
    }
}
