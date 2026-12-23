<?php

namespace Tests\Feature\Claims;

use App\Models\AuditEntry;
use App\Models\Branch;
use App\Models\Company;
use App\Models\InsuranceClaim;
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

/** B11.4 — remittance posting: sponsor settlement legs stamp
 *  paid_total and roll both invoice and claim status (F-10). Posting
 *  is a create-cap act on the finance desk (no till — D1); reversing
 *  is Z-4 second-user with no override; client_ref replays per claim
 *  (V-8). Legs must ride THIS claim and sum exactly to the amount. */
class RemittanceTest extends TestCase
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

    /** Submitted claim over a bill set (one or many invoices). */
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

    // ---------------- post ----------------

    public function test_post_mints_rmt_fills_oldest_first_and_rolls_everything(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $claim = $this->submittedClaim($user, $patient, $link, [200, 80]);
        [$a, $b] = $claim->invoices()->orderBy('id')->get()->all();

        $r = $this->svc->postRemittance($claim, 250, 'bank', 'TT-99', null, null, $user);

        $this->assertStringStartsWith('RMT', $r->remittance_number);
        $this->assertSame('posted', $r->status);
        $this->assertSame($claim->id, $r->insurance_claim_id);
        $this->assertSame($user->id, $r->received_by);
        // Oldest-first fill: 200 lands fully on the older bill, 50 on the second.
        $this->assertEquals(200.0, (float) InsuranceRemittanceAllocation::where('invoice_id', $a->id)->value('amount'));
        $this->assertEquals(50.0, (float) InsuranceRemittanceAllocation::where('invoice_id', $b->id)->value('amount'));
        $this->assertSame('paid', $a->fresh()->status);
        $this->assertSame('part_paid', $b->fresh()->status);
        $this->assertEquals(30.0, $b->fresh()->balanceDue());
        $this->assertSame('part_paid', $claim->fresh()->status);
        $this->assertDatabaseHas('insurance_claim_events', [
            'insurance_claim_id' => $claim->id, 'event' => 'remitted',
        ]);
        $this->assertDatabaseHas('insurance_claim_events', [
            'insurance_claim_id' => $claim->id, 'event' => 'part_paid',
        ]);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B11.4',
        ]);
    }

    public function test_full_remittance_rolls_paid(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $claim = $this->submittedClaim($user, $patient, $link, [200]);

        $this->svc->postRemittance($claim, 200, 'cheque', 'CHQ-1', null, null, $user);

        $this->assertSame('paid', $claim->fresh()->status);
        $this->assertSame('paid', $claim->invoices()->first()->fresh()->status);
        $this->assertDatabaseHas('insurance_claim_events', [
            'insurance_claim_id' => $claim->id, 'event' => 'paid',
        ]);
    }

    public function test_client_ref_replays_the_original(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $claim = $this->submittedClaim($user, $patient, $link, [200]);

        $first = $this->svc->postRemittance($claim, 100, 'bank', 'T1', null, 'ref-abc', $user);
        $second = $this->svc->postRemittance($claim, 100, 'bank', 'T1', null, 'ref-abc', $user);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, InsuranceRemittance::where('insurance_claim_id', $claim->id)->count());
        $this->assertEquals(100.0, (float) $claim->fresh()->amountPaid());
    }

    public function test_over_remittance_refused(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $claim = $this->submittedClaim($user, $patient, $link, [200]);

        try {
            $this->svc->postRemittance($claim, 250, 'bank', 'T', null, null, $user);
            $this->fail('expected validation');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount', $e->errors());
        }
    }

    public function test_explicit_leg_on_a_foreign_invoice_refused(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $claim = $this->submittedClaim($user, $patient, $link, [200]);
        $foreign = $this->openInvoice($user, 50, $patient);

        try {
            $this->svc->postRemittance($claim, 50, 'bank', 'T',
                [$foreign->id => 50], null, $user);
            $this->fail('expected validation');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('allocations', $e->errors());
        }
    }

    public function test_legs_must_sum_to_the_amount(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $claim = $this->submittedClaim($user, $patient, $link, [200, 80]);
        $a = $claim->invoices()->orderBy('id')->first();

        try {
            $this->svc->postRemittance($claim, 200, 'bank', 'T',
                [$a->id => 100], null, $user); // 100 ≠ 200
            $this->fail('expected validation');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('allocations', $e->errors());
        }
    }

    public function test_explicit_allocations_honored_when_they_sum(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $claim = $this->submittedClaim($user, $patient, $link, [200, 80]);
        [$a, $b] = $claim->invoices()->orderBy('id')->get()->all();

        $this->svc->postRemittance($claim, 80, 'bank', 'T',
            [$b->id => 80], null, $user);

        $this->assertEquals(0, (int) InsuranceRemittanceAllocation::where('invoice_id', $a->id)->count());
        $this->assertSame('paid', $b->fresh()->status);
        $this->assertSame('unpaid', $a->fresh()->status);
        $this->assertSame('part_paid', $claim->fresh()->status);
    }

    public function test_bank_settlement_needs_a_reference(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $claim = $this->submittedClaim($user, $patient, $link, [200]);

        try {
            $this->svc->postRemittance($claim, 100, 'bank', null, null, null, $user);
            $this->fail('expected validation');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reference', $e->errors());
        }
        // Cash needs none.
        $r = $this->svc->postRemittance($claim, 100, 'cash', null, null, null, $user);
        $this->assertSame('posted', $r->status);
    }

    public function test_dead_claim_takes_no_remittance(): void
    {
        $user = $this->makeUser();
        $mate = $this->colleague($user);
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $claim = $this->submittedClaim($user, $patient, $link, [200]);
        $this->svc->cancelClaim($claim, 'Dead paper.', $mate);

        try {
            $this->svc->postRemittance($claim->fresh(), 100, 'bank', 'T', null, null, $user);
            $this->fail('expected validation');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('claim', $e->errors());
        }
    }

    // ---------------- reverse ----------------

    public function test_reverse_refuses_the_poster_z4(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $claim = $this->submittedClaim($user, $patient, $link, [200]);
        $r = $this->svc->postRemittance($claim, 100, 'bank', 'T', null, null, $user);

        try {
            $this->svc->reverseRemittance($r, 'Posted twice.', $user);
            $this->fail('expected validation');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('remittance', $e->errors());
        }
        $this->assertSame('posted', $r->fresh()->status);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied', 'page_key' => 'B11.4',
        ]);
    }

    public function test_second_user_reverse_unwinds_legs_and_reopens_claim(): void
    {
        $user = $this->makeUser();
        $mate = $this->colleague($user);
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $claim = $this->submittedClaim($user, $patient, $link, [200]);
        $invoice = $claim->invoices()->first();
        $r = $this->svc->postRemittance($claim, 200, 'bank', 'T', null, null, $user);
        $this->assertSame('paid', $claim->fresh()->status);

        $r = $this->svc->reverseRemittance($r, 'Insurer recalled the TT.', $mate);

        $this->assertSame('reversed', $r->status);
        $this->assertSame($mate->id, $r->reversed_by);
        $this->assertSame('Insurer recalled the TT.', $r->reversed_reason);
        $this->assertEquals(0.0, (float) $invoice->fresh()->paid_total);
        $this->assertSame('unpaid', $invoice->fresh()->status);
        $this->assertSame('submitted', $claim->fresh()->status);
        $this->assertDatabaseHas('insurance_claim_events', [
            'insurance_claim_id' => $claim->id, 'event' => 'reversed',
        ]);
    }

    public function test_reverse_requires_a_reason(): void
    {
        $user = $this->makeUser();
        $mate = $this->colleague($user);
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $claim = $this->submittedClaim($user, $patient, $link, [200]);
        $r = $this->svc->postRemittance($claim, 100, 'bank', 'T', null, null, $user);

        try {
            $this->svc->reverseRemittance($r, '  ', $mate);
            $this->fail('expected validation');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reason', $e->errors());
        }
    }

    public function test_already_reversed_refuses_again(): void
    {
        $user = $this->makeUser();
        $mate = $this->colleague($user);
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $claim = $this->submittedClaim($user, $patient, $link, [200]);
        $r = $this->svc->postRemittance($claim, 100, 'bank', 'T', null, null, $user);
        $this->svc->reverseRemittance($r, 'Recall.', $mate);

        try {
            $this->svc->reverseRemittance($r->fresh(), 'Again.', $user);
            $this->fail('expected validation');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('remittance', $e->errors());
        }
    }

    // ---------------- HTTP wire ----------------

    public function test_remit_gates_on_cap_and_rolls_status(): void
    {
        $user = $this->makeUser();
        $mate = $this->colleague($user);
        $this->grant($user, ['B11.4' => ['create'], 'B11.3' => ['view']]);
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $claim = $this->submittedClaim($user, $patient, $link, [200]);

        // Mate holds no B11.4 — 403 and nothing posts.
        $this->actingAs($mate)->post("/billing/claims/{$claim->id}/remittances", [
            'amount' => 200, 'method' => 'bank', 'reference' => 'T',
        ])->assertForbidden();

        $this->actingAs($user)->post("/billing/claims/{$claim->id}/remittances", [
            'amount' => 200, 'method' => 'bank', 'reference' => 'T',
        ])->assertRedirect();
        $this->assertSame('paid', $claim->fresh()->status);
    }

    public function test_cross_tenant_remittance_route_404s(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B11.4' => ['create', 'void'], 'B11.3' => ['view']]);
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $claim = $this->submittedClaim($user, $patient, $link, [200]);
        $r = $this->svc->postRemittance($claim, 100, 'bank', 'T', null, null, $user);

        $outsider = User::factory()->create(['password' => 'x', 'status' => 'active']);
        $otherCompany = Company::firstOrCreate(['code' => 'OTHER'], ['name' => 'Other', 'is_active' => true]);
        $otherBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);
        $outsider->forceFill(['company_id' => $otherCompany->id, 'branch_id' => $otherBranch->id])->save();
        $this->grant($outsider, ['B11.4' => ['create', 'void'], 'B11.3' => ['view']]);

        $this->actingAs($outsider)->post("/billing/claims/{$claim->id}/remittances", [
            'amount' => 10, 'method' => 'cash',
        ])->assertNotFound();
        $this->actingAs($outsider)->post("/billing/remittances/{$r->id}/reverse", [
            'reason' => 'Not yours.',
        ])->assertNotFound();
    }
}
