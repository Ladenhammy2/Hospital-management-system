<?php

namespace Tests\Feature\Claims;

use App\Models\Branch;
use App\Models\Company;
use App\Models\InsuranceClaim;
use App\Models\InsurancePreauth;
use App\Models\InsuranceRemittance;
use App\Models\InsuranceRemittanceAllocation;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Patient;
use App\Models\PatientSponsor;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Sponsor;
use App\Models\User;
use App\Services\ChargeService;
use App\Services\ClaimService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** B11.5 — rejection & resubmission: the insurer's rejection is a
 *  recorded fact (mandatory reason + their ref — F-4, no Z-4). Dead
 *  paper resubmits on the same claim number with attempt++ and a
 *  re-derived amount; the armed-sponsor pre-auth gate re-runs. A
 *  part-paid rejection keeps its money legs — the paper dies, the
 *  money doesn't. */
class RejectionTest extends TestCase
{
    use RefreshDatabase;

    protected ClaimService $svc;
    protected ChargeService $charges;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = app(ClaimService::class);
        $this->charges = app(ChargeService::class);
    }

    protected function makeUser(): User
    {
        $company = Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $branch = Branch::factory()->create(['company_id' => $company->id]);

        $user = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $user->forceFill(['company_id' => $company->id, 'branch_id' => $branch->id])->save();

        return $user;
    }

    protected function colleague(User $user): User
    {
        $mate = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $mate->forceFill(['company_id' => $user->company_id, 'branch_id' => $user->branch_id])->save();

        return $mate;
    }

    protected function grant(User $user, array $grants): Role
    {
        $role = new Role;
        $role->forceFill([
            'name' => 'Test Role '.fake()->unique()->numberBetween(1, 9999),
            'data_scope' => 'facility',
            'company_id' => $user->company_id,
        ]);
        $role->save();

        foreach ($grants as $pageKey => $caps) {
            RolePermission::create(array_merge(
                ['role_id' => $role->id, 'page_key' => $pageKey],
                collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                    ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
            ));
        }

        $user->forceFill(['primary_role_id' => $role->id])->save();

        return $role;
    }

    protected function tenant(User $user): void
    {
        TenantContext::set($user->company_id, $user->branch_id);
    }

    protected function patient(User $user): Patient
    {
        $this->tenant($user);

        return Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
    }

    protected function sponsorLink(User $user, Patient $patient, array $sponsorAttrs = []): PatientSponsor
    {
        $this->tenant($user);
        $sponsor = Sponsor::create(array_merge([
            'code' => 'S'.fake()->unique()->numberBetween(100, 9999),
            'name' => 'National Insurer', 'sponsor_type' => 'insurer',
            'active' => true, 'display_order' => 0,
        ], $sponsorAttrs));

        return PatientSponsor::create([
            'patient_id' => $patient->id, 'sponsor_id' => $sponsor->id,
            'member_no' => 'MBR-1', 'is_primary' => true,
        ]);
    }

    protected function openInvoice(User $user, float $total, Patient $patient): Invoice
    {
        $invoice = Invoice::create([
            'patient_id' => $patient->id,
            'invoice_number' => 'INV-T'.str_pad((string) fake()->unique()->numberBetween(1, 99999), 5, '0', STR_PAD_LEFT),
            'status' => 'unpaid', 'total' => $total, 'paid_total' => 0,
            'source_type' => 'manual',
        ]);
        InvoiceItem::create([
            'invoice_id' => $invoice->id, 'description' => 'Seed line',
            'quantity' => 1, 'unit_price' => $total, 'total' => $total,
        ]);

        return $invoice;
    }

    protected function submittedClaim(User $user, Patient $patient, PatientSponsor $link,
        array $totals): InsuranceClaim
    {
        $invoices = collect($totals)->map(fn ($t) => $this->openInvoice($user, $t, $patient));
        foreach ($invoices as $inv) {
            $this->charges->assignPayer($inv, 'sponsor', $link, $user);
        }
        $claim = $this->charges->prepareClaim($invoices->map->fresh()->all(), null, $user);

        return $this->charges->submitClaim($claim, $user);
    }

    protected function approvedPreauth(User $user, PatientSponsor $link, float $amount,
        ?string $validTo = null): InsurancePreauth
    {
        $pa = $this->svc->requestPreauth($link, $amount, null, null, $user);
        $this->svc->submitPreauth($pa, $user);

        return $this->svc->recordVerdict($pa->fresh(), 'approved', $amount, 'AUTH-1',
            ['from' => null, 'to' => $validTo], null, $user);
    }

    // ---------------- reject ----------------

    public function test_reject_records_the_fact_with_reason_and_ref(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $claim = $this->submittedClaim($user, $patient, $link, [200]);

        $claim = $this->svc->rejectClaim($claim, 'Member not in force at service date.', 'REJ-7741', $user);

        $this->assertSame('rejected', $claim->status);
        $this->assertSame('Member not in force at service date.', $claim->rejection_reason);
        $this->assertSame('REJ-7741', $claim->rejection_ref);
        $this->assertSame($user->id, $claim->rejected_by);
        $this->assertDatabaseHas('insurance_claim_events', [
            'insurance_claim_id' => $claim->id, 'event' => 'rejected',
        ]);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'B11.5',
        ]);
    }

    public function test_reject_requires_the_insurers_reason(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $claim = $this->submittedClaim($user, $patient, $link, [200]);

        try {
            $this->svc->rejectClaim($claim, '  ', null, $user);
            $this->fail('expected validation');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reason', $e->errors());
        }
        $this->assertSame('submitted', $claim->fresh()->status);
    }

    public function test_draft_and_dead_paper_cant_be_rejected(): void
    {
        $user = $this->makeUser();
        $mate = $this->colleague($user);
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);

        // draft — never left the building
        $invoice = $this->openInvoice($user, 100, $patient);
        $this->charges->assignPayer($invoice, 'sponsor', $link, $user);
        $draft = $this->charges->prepareClaim($invoice->fresh(), null, $user);
        try {
            $this->svc->rejectClaim($draft, 'Nope.', null, $user);
            $this->fail('expected validation');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('claim', $e->errors());
        }

        // cancelled — dead already
        $claim = $this->submittedClaim($user, $patient, $link, [100]);
        $this->svc->cancelClaim($claim, 'Gone.', $mate);
        try {
            $this->svc->rejectClaim($claim->fresh(), 'Nope.', null, $user);
            $this->fail('expected validation');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('claim', $e->errors());
        }
    }

    public function test_part_paid_rejection_keeps_its_money_legs(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $claim = $this->submittedClaim($user, $patient, $link, [200]);
        $invoice = $claim->invoices()->first();
        $this->svc->postRemittance($claim, 120, 'bank', 'T', null, null, $user);
        $this->assertSame('part_paid', $claim->fresh()->status);

        $claim = $this->svc->rejectClaim($claim->fresh(), 'Balance over limit — short-paid.', 'SP-1', $user);

        // The paper is dead but the 120 that landed stays real.
        $this->assertSame('rejected', $claim->status);
        $this->assertEquals(120.0, (float) $invoice->fresh()->paid_total);
        $this->assertSame('part_paid', $invoice->fresh()->status);
        $this->assertEquals(120.0, $claim->fresh()->amountPaid());
    }

    // ---------------- resubmit ----------------

    public function test_resubmit_sends_same_paper_back_out(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $claim = $this->submittedClaim($user, $patient, $link, [200]);
        $number = $claim->claim_number;
        $this->svc->rejectClaim($claim, 'Docs incomplete.', 'R-1', $user);

        $claim = $this->svc->resubmitClaim($claim->fresh(), 'Discharge summary attached.', $user);

        $this->assertSame('resubmitted', $claim->status);
        $this->assertSame($number, $claim->claim_number); // V-8 — same paper
        $this->assertSame(2, $claim->attempt);
        $this->assertSame($user->id, $claim->resubmitted_by);
        $this->assertDatabaseHas('insurance_claim_events', [
            'insurance_claim_id' => $claim->id, 'event' => 'resubmitted',
        ]);
    }

    public function test_resubmit_rederives_amount_from_live_bills(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $claim = $this->submittedClaim($user, $patient, $link, [200, 80]);
        $this->svc->rejectClaim($claim, 'Recheck.', null, $user);

        // A bill on the set got cancelled while rejected — amount shrinks.
        $bill = $claim->invoices()->orderByDesc('id')->first();
        $bill->forceFill(['status' => 'cancelled'])->save();

        $claim = $this->svc->resubmitClaim($claim->fresh(), null, $user);

        $this->assertEquals(200.0, (float) $claim->amount);
        $this->assertSame('resubmitted', $claim->status);
    }

    public function test_resubmit_regates_armed_preauth(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient, ['requires_preauth' => true]);
        $this->approvedPreauth($user, $link, 500, now()->addDays(2)->toDateString());
        $claim = $this->submittedClaim($user, $patient, $link, [200]);
        $this->svc->rejectClaim($claim, 'Coding mismatch.', 'R-2', $user);

        // Pre-auth window lapsed while the claim sat rejected.
        $claim->fresh()->preauth->forceFill(['valid_to' => now()->subDay()->toDateString()])->save();

        try {
            $this->svc->resubmitClaim($claim->fresh(), null, $user);
            $this->fail('expected validation');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('preauth', $e->errors());
        }
        $this->assertSame('rejected', $claim->fresh()->status);
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B11.1']);
    }

    public function test_live_paper_cant_resubmit(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $claim = $this->submittedClaim($user, $patient, $link, [200]);

        try {
            $this->svc->resubmitClaim($claim, null, $user);
            $this->fail('expected validation');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('claim', $e->errors());
        }
        $this->assertSame('submitted', $claim->fresh()->status);
    }

    // ---------------- HTTP wire ----------------

    public function test_reject_and_resubmit_gate_on_b115_caps(): void
    {
        $user = $this->makeUser();
        $mate = $this->colleague($user);
        $this->grant($user, ['B11.5' => ['edit', 'create'], 'B11.3' => ['view']]);
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $claim = $this->submittedClaim($user, $patient, $link, [200]);

        // Mate holds nothing — both verbs 403.
        $this->actingAs($mate)->post("/billing/claims/{$claim->id}/reject",
            ['reason' => 'Not yours.'])->assertForbidden();
        $this->actingAs($mate)->post("/billing/claims/{$claim->id}/resubmit")
            ->assertForbidden();

        // Holder records the rejection, then resubmits.
        $this->actingAs($user)->post("/billing/claims/{$claim->id}/reject",
            ['reason' => 'Non-disclosure.', 'insurer_ref' => 'X-9'])->assertRedirect();
        $this->assertSame('rejected', $claim->fresh()->status);

        $this->actingAs($user)->post("/billing/claims/{$claim->id}/resubmit")
            ->assertRedirect();
        $this->assertSame('resubmitted', $claim->fresh()->status);
        $this->assertSame(2, $claim->fresh()->attempt);
    }
}
