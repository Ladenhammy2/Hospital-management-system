<?php

namespace Tests\Feature\Claims;

use App\Models\AuditEntry;
use App\Models\Branch;
use App\Models\Company;
use App\Models\InsuranceClaim;
use App\Models\InsuranceClaimEvent;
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

/** B11.2/B11.3 — claim lifecycle after submission: insurer
 *  query/answer on the same paper, withdrawal (Z-4 second user once
 *  sent), money freeze, and the append-only event feed powering the
 *  tracking page. */
class ClaimTrackingTest extends TestCase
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

    /** Draft claim on a sponsor-billed invoice. */
    protected function claimFor(User $user, Patient $patient, PatientSponsor $link,
        float $total = 200): InsuranceClaim
    {
        $invoice = $this->openInvoice($user, $total, $patient);
        $this->charges->assignPayer($invoice, 'sponsor', $link, $user);

        return $this->charges->prepareClaim($invoice->fresh(), null, $user);
    }

    /** Draft → submitted in one hop. */
    protected function submittedClaim(User $user, Patient $patient, PatientSponsor $link,
        float $total = 200): InsuranceClaim
    {
        return $this->charges->submitClaim($this->claimFor($user, $patient, $link, $total), $user);
    }

    protected function approvedPreauth(User $user, PatientSponsor $link, float $amount,
        ?string $validTo = null): InsurancePreauth
    {
        $pa = $this->svc->requestPreauth($link, $amount, null, null, $user);
        $this->svc->submitPreauth($pa, $user);

        return $this->svc->recordVerdict($pa->fresh(), 'approved', $amount, 'AUTH-1',
            ['from' => null, 'to' => $validTo], null, $user);
    }

    /** A posted remittance leg — the money Phase 3 will mint; seeded
     *  straight here to test the lifecycle's money freeze. */
    protected function remitLeg(User $user, InsuranceClaim $claim, Invoice $invoice, float $amount): void
    {
        $r = InsuranceRemittance::create([
            'remittance_number' => 'RMT-T'.fake()->unique()->numberBetween(1, 99999),
            'sponsor_id' => $claim->sponsor_id, 'claim_id' => $claim->id,
            'amount' => $amount, 'method' => 'bank', 'reference' => 'TT-1',
            'status' => 'posted', 'received_by' => $user->id, 'received_at' => now(),
        ]);
        InsuranceRemittanceAllocation::create([
            'insurance_remittance_id' => $r->id, 'invoice_id' => $invoice->id, 'amount' => $amount,
        ]);
        $invoice->forceFill(['paid_total' => $amount, 'status' => $amount >= $invoice->total ? 'paid' : 'part_paid'])->save();
        $claim->forceFill(['status' => $amount >= $claim->amount ? 'paid' : 'part_paid'])->save();
    }

    // ---------------- query / answer ----------------

    public function test_draft_claim_cant_be_queried(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $claim = $this->claimFor($user, $patient, $link);

        try {
            $this->svc->queryClaim($claim, 'Who authorized this?', $user);
            $this->fail('expected validation');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('claim', $e->errors());
        }
        $this->assertSame('draft', $claim->fresh()->status);
    }

    public function test_query_pauses_paper_and_writes_the_event(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $claim = $this->submittedClaim($user, $patient, $link);

        $claim = $this->svc->queryClaim($claim, 'Send the discharge summary.', $user);

        $this->assertSame('queried', $claim->status);
        $this->assertSame('Send the discharge summary.', $claim->query_note);
        $this->assertSame($user->id, $claim->queried_by);
        $this->assertDatabaseHas('insurance_claim_events', [
            'insurance_claim_id' => $claim->id, 'event' => 'queried',
        ]);
        $this->assertNotNull($claim->fresh()->last_event_at);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'B11.3',
        ]);
    }

    public function test_query_requires_a_note(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $claim = $this->submittedClaim($user, $patient, $link);

        try {
            $this->svc->queryClaim($claim, '  ', $user);
            $this->fail('expected validation');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('note', $e->errors());
        }
    }

    public function test_answer_resubmits_bumps_attempt_and_rederives_amount(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $claim = $this->submittedClaim($user, $patient, $link, 200);
        $this->svc->queryClaim($claim, 'Clarify the charges.', $user);

        // Bill set grew while the insurer held the query — amount re-derives.
        $extra = $this->openInvoice($user, 80, $patient);
        $this->charges->assignPayer($extra, 'sponsor', $link, $user);
        $extra->forceFill(['insurance_claim_id' => $claim->id])->save();

        $claim = $this->svc->answerQuery($claim->fresh(), 'Summary attached.', $user);

        $this->assertSame('resubmitted', $claim->status);
        $this->assertSame(2, $claim->attempt);
        $this->assertEquals(280.0, (float) $claim->amount);
        $this->assertSame($user->id, $claim->resubmitted_by);
        $this->assertDatabaseHas('insurance_claim_events', [
            'insurance_claim_id' => $claim->id, 'event' => 'answered',
        ]);
    }

    public function test_answer_regates_preauth_when_armed_and_window_lapsed(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient, ['requires_preauth' => true]);
        $this->approvedPreauth($user, $link, 500, now()->addDays(2)->toDateString());
        $claim = $this->submittedClaim($user, $patient, $link, 200);
        $this->svc->queryClaim($claim, 'Verify eligibility.', $user);

        // Window lapses while the claim sits in the query pile.
        $claim->preauth->forceFill(['valid_to' => now()->subDay()->toDateString()])->save();

        try {
            $this->svc->answerQuery($claim->fresh(), 'Eligibility confirmed.', $user);
            $this->fail('expected validation');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('preauth', $e->errors());
        }
        $this->assertSame('queried', $claim->fresh()->status);
        // Denied attempt audited outside the rolled-back tx.
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B11.1']);
    }

    // ---------------- cancel ----------------

    public function test_cancel_draft_frees_the_bill_set(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $claim = $this->claimFor($user, $patient, $link);
        $invoiceId = $claim->invoices()->value('id');

        $claim = $this->svc->cancelClaim($claim, 'Prepared in error.', $user);

        $this->assertSame('cancelled', $claim->status);
        $this->assertSame('Prepared in error.', $claim->cancel_reason);
        $this->assertNull(Invoice::find($invoiceId)->insurance_claim_id);
        $this->assertDatabaseHas('insurance_claim_events', [
            'insurance_claim_id' => $claim->id, 'event' => 'cancelled',
        ]);
    }

    public function test_cancel_sent_paper_refuses_the_sender(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $claim = $this->submittedClaim($user, $patient, $link);

        try {
            $this->svc->cancelClaim($claim, 'Wrong paper.', $user);
            $this->fail('expected validation');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('claim', $e->errors());
        }
        $this->assertSame('submitted', $claim->fresh()->status);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied', 'page_key' => 'B11.2',
        ]);
    }

    public function test_second_user_cancels_sent_paper(): void
    {
        $user = $this->makeUser();
        $mate = $this->colleague($user);
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $claim = $this->submittedClaim($user, $patient, $link);
        $invoiceId = $claim->invoices()->value('id');

        $claim = $this->svc->cancelClaim($claim, 'Member moved schemes.', $mate);

        $this->assertSame('cancelled', $claim->status);
        $this->assertNull(Invoice::find($invoiceId)->insurance_claim_id);
    }

    public function test_cancel_refuses_once_insurer_money_landed(): void
    {
        $user = $this->makeUser();
        $mate = $this->colleague($user);
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $claim = $this->submittedClaim($user, $patient, $link, 200);
        $invoice = $claim->invoices()->first();
        $this->remitLeg($user, $claim, $invoice, 100);

        try {
            $this->svc->cancelClaim($claim->fresh(), 'Withdraw.', $mate);
            $this->fail('expected validation');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('claim', $e->errors());
        }
        $this->assertSame('part_paid', $claim->fresh()->status);
    }

    public function test_dead_paper_refuses_every_verb(): void
    {
        $user = $this->makeUser();
        $mate = $this->colleague($user);
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $claim = $this->submittedClaim($user, $patient, $link);
        $this->svc->cancelClaim($claim, 'Done with it.', $mate);
        $claim = $claim->fresh();

        foreach ([
            fn () => $this->svc->queryClaim($claim, 'q?', $mate),
            fn () => $this->svc->answerQuery($claim, 'a.', $mate),
            fn () => $this->svc->cancelClaim($claim, 'again.', $mate),
        ] as $verb) {
            try {
                $verb();
                $this->fail('expected validation');
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }
    }

    // ---------------- HTTP wire ----------------

    public function test_tracking_page_renders_for_viewer(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B11.3' => ['view']]);
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $claim = $this->submittedClaim($user, $patient, $link);
        $this->svc->queryClaim($claim, 'Question on file.', $user);

        $res = $this->actingAs($user)->get("/billing/claims/{$claim->id}");

        $res->assertOk();
        $res->assertInertia(fn ($p) => $p
            ->component('Billing/ClaimShow')
            ->where('claim.status', 'queried')
            ->has('events', 3) // prepared, submitted, queried
            ->has('invoices', 1));
    }

    public function test_lifecycle_verbs_gate_on_caps(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B11.3' => ['view']]); // view only — no edit/void
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $claim = $this->submittedClaim($user, $patient, $link);

        $this->actingAs($user)->post("/billing/claims/{$claim->id}/query", ['note' => 'x?'])
            ->assertForbidden();
        $this->actingAs($user)->post("/billing/claims/{$claim->id}/cancel", ['reason' => 'x.'])
            ->assertForbidden();
        $this->assertSame('submitted', $claim->fresh()->status);
    }

    public function test_cross_tenant_claim_is_invisible(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B11.3' => ['view'], 'B11.2' => ['edit']]);
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $claim = $this->submittedClaim($user, $patient, $link);

        // An outsider in another company — same URL, 404.
        $outsider = User::factory()->create(['password' => 'x', 'status' => 'active']);
        $otherCompany = Company::firstOrCreate(['code' => 'OTHER'], ['name' => 'Other', 'is_active' => true]);
        $otherBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);
        $outsider->forceFill(['company_id' => $otherCompany->id, 'branch_id' => $otherBranch->id])->save();
        $this->grant($outsider, ['B11.3' => ['view'], 'B11.2' => ['edit']]);

        $this->actingAs($outsider)->get("/billing/claims/{$claim->id}")->assertNotFound();
        $this->actingAs($outsider)->post("/billing/claims/{$claim->id}/query", ['note' => 'hi there'])
            ->assertNotFound();
    }
}
