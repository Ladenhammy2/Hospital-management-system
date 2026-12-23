<?php

namespace Tests\Feature\Claims;

use App\Models\AuditEntry;
use App\Models\Branch;
use App\Models\Company;
use App\Models\InsuranceClaim;
use App\Models\InsuranceClaimEvent;
use App\Models\InsurancePreauth;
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

/** B11.1 — pre-authorization: PAU-* requests ride coverage links;
 *  the insurer's verdict is an approve-cap act. Armed sponsors
 *  (sponsors.requires_preauth) gate claim submission on a covering
 *  approved pre-auth with headroom — refusal audits a denied entry
 *  written OUTSIDE the rolled-back transaction. */
class PreauthTest extends TestCase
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

    /** Draft claim on an armed/unarmed sponsor-billed invoice. */
    protected function claimFor(User $user, Patient $patient, PatientSponsor $link,
        float $total = 200): InsuranceClaim
    {
        $invoice = $this->openInvoice($user, $total, $patient);
        $this->charges->assignPayer($invoice, 'sponsor', $link, $user);

        return $this->charges->prepareClaim($invoice->fresh(), null, $user);
    }

    /** Approved pre-auth covering a coverage link. */
    protected function approvedPreauth(User $user, PatientSponsor $link, float $amount,
        ?string $validTo = null): InsurancePreauth
    {
        $pa = $this->svc->requestPreauth($link, $amount, null, null, $user);
        $this->svc->submitPreauth($pa, $user);

        return $this->svc->recordVerdict($pa->fresh(), 'approved', $amount, 'AUTH-1',
            ['from' => null, 'to' => $validTo], null, $user);
    }

    // ---------------- request / lifecycle ----------------

    public function test_request_creates_a_numbered_draft_and_audits(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);

        $pa = $this->svc->requestPreauth($link, 500, ['from' => '2026-01-01'], 'scope scan', $user);

        $this->assertStringStartsWith('PAU', $pa->preauth_number);
        $this->assertSame('draft', $pa->status);
        $this->assertSame($link->id, $pa->patient_sponsor_id);
        $this->assertSame($link->sponsor_id, $pa->sponsor_id);
        $this->assertEquals(500.0, (float) $pa->amount_requested);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'module' => 'billing', 'page_key' => 'B11.1',
        ]);
    }

    public function test_request_refuses_out_of_force_coverage(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $link->forceFill(['valid_to' => now()->subDay()->toDateString()])->save();

        try {
            $this->svc->requestPreauth($link->fresh(), 100, null, null, $user);
            $this->fail('expected validation');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('coverage', $e->errors());
        }
    }

    public function test_request_refuses_nonpositive_amount(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);

        $this->expectException(ValidationException::class);
        $this->svc->requestPreauth($link, 0, null, null, $user);
    }

    public function test_submit_then_approve_stamps_the_verdict(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);

        $pa = $this->svc->requestPreauth($link, 500, null, null, $user);
        $pa = $this->svc->submitPreauth($pa, $user);
        $this->assertSame('submitted', $pa->status);

        $pa = $this->svc->recordVerdict($pa, 'approved', 400, 'AUTH-9',
            ['from' => null, 'to' => '2030-01-01'], null, $user);

        $this->assertSame('approved', $pa->status);
        $this->assertEquals(400.0, (float) $pa->amount_approved);
        $this->assertSame('AUTH-9', $pa->insurer_ref);
        $this->assertSame($user->id, $pa->decided_by);
        $this->assertTrue($pa->isUsable());
        $this->assertEquals(400.0, $pa->remainingApproved());
    }

    public function test_approval_requires_a_granted_amount(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $pa = $this->svc->submitPreauth(
            $this->svc->requestPreauth($link, 500, null, null, $user), $user);

        try {
            $this->svc->recordVerdict($pa, 'approved', null, null, null, null, $user);
            $this->fail('expected validation');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount_approved', $e->errors());
        }
    }

    public function test_rejection_requires_the_insurers_reason(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $pa = $this->svc->submitPreauth(
            $this->svc->requestPreauth($link, 500, null, null, $user), $user);

        try {
            $this->svc->recordVerdict($pa, 'rejected', null, null, null, '  ', $user);
            $this->fail('expected validation');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reason', $e->errors());
        }
    }

    public function test_verdict_refuses_on_a_draft(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $pa = $this->svc->requestPreauth($link, 500, null, null, $user);

        $this->expectException(ValidationException::class);
        $this->svc->recordVerdict($pa, 'approved', 100, null, null, null, $user);
    }

    // ---------------- the gate on claim submission ----------------

    public function test_armed_sponsor_blocks_submission_without_coverage(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient, ['requires_preauth' => true]);
        $claim = $this->claimFor($user, $patient, $link, 300);

        try {
            $this->charges->submitClaim($claim, $user);
            $this->fail('expected refusal');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('preauth', $e->errors());
        }

        // The denied audit survives — the claim stays a draft.
        $this->assertSame('draft', $claim->fresh()->status);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied', 'page_key' => 'B11.1',
        ]);
    }

    public function test_covering_preauth_lets_the_claim_submit(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient, ['requires_preauth' => true]);
        $pa = $this->approvedPreauth($user, $link, 500, '2030-01-01');
        $claim = $this->claimFor($user, $patient, $link, 300);

        // prepareClaim attached the covering pre-auth already.
        $this->assertSame($pa->id, $claim->fresh()->preauth_id);

        $claim = $this->charges->submitClaim($claim, $user);
        $this->assertSame('submitted', $claim->status);
        $this->assertSame($pa->id, $claim->preauth_id);

        // Headroom consumed — derived, not typed (F-10).
        $this->assertEquals(200.0, $pa->fresh()->remainingApproved());
        $this->assertDatabaseHas('insurance_claim_events', [
            'insurance_claim_id' => $claim->id, 'event' => 'submitted',
        ]);
    }

    public function test_partial_headroom_refuses(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient, ['requires_preauth' => true]);
        $this->approvedPreauth($user, $link, 100);
        $claim = $this->claimFor($user, $patient, $link, 200);

        $this->expectException(ValidationException::class);
        $this->charges->submitClaim($claim, $user);
    }

    public function test_expired_preauth_does_not_cover(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient, ['requires_preauth' => true]);
        $this->approvedPreauth($user, $link, 500, now()->subDay()->toDateString());
        $claim = $this->claimFor($user, $patient, $link, 200);

        $this->expectException(ValidationException::class);
        $this->charges->submitClaim($claim, $user);
    }

    public function test_unarmed_sponsor_submits_without_preauth(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient); // requires_preauth false
        $claim = $this->claimFor($user, $patient, $link, 200);

        $claim = $this->charges->submitClaim($claim, $user);
        $this->assertSame('submitted', $claim->status);
        $this->assertNull($claim->preauth_id);
    }

    public function test_over_limit_set_flags_the_claim(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $link->forceFill(['coverage_limit' => 100])->save();
        $claim = $this->claimFor($user, $patient, $link->fresh(), 200);

        $this->assertTrue((bool) $claim->exceeds_limit);
    }

    // ---------------- HTTP ----------------

    public function test_http_wire_request_submit_verdict(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B11.1' => ['view', 'create', 'approve']]);
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);

        $this->actingAs($user)->post('/billing/preauths', [
            'patient_sponsor_id' => $link->id, 'amount' => 400,
        ])->assertRedirect();
        $pa = InsurancePreauth::sole();
        $this->assertSame('draft', $pa->status);

        $this->actingAs($user)->post("/billing/preauths/{$pa->id}/submit")->assertRedirect();
        $this->assertSame('submitted', $pa->fresh()->status);

        $this->actingAs($user)->post("/billing/preauths/{$pa->id}/verdict", [
            'verdict' => 'approved', 'amount_approved' => 350, 'insurer_ref' => 'AX-1',
        ])->assertRedirect();
        $this->assertSame('approved', $pa->fresh()->status);
        $this->assertEquals(350.0, (float) $pa->fresh()->amount_approved);

        // Register + detail JSON.
        $this->actingAs($user)->get('/billing/preauths')
            ->assertInertia(fn ($p) => $p->has('rows', 1)->where('stats.approved', 1));
        $this->actingAs($user)->getJson("/billing/preauths/{$pa->id}")
            ->assertOk()->assertJsonPath('preauth.number', $pa->preauth_number);
    }

    public function test_caps_gate_create_and_verdict(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B11.1' => ['view']]);
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $pa = $this->svc->submitPreauth(
            $this->svc->requestPreauth($link, 100, null, null, $user), $user);

        $this->actingAs($user)->post('/billing/preauths', [
            'patient_sponsor_id' => $link->id, 'amount' => 100,
        ])->assertForbidden();
        $this->actingAs($user)->post("/billing/preauths/{$pa->id}/verdict", [
            'verdict' => 'approved', 'amount_approved' => 100,
        ])->assertForbidden();

        // A create-cap holder still can't record the insurer verdict —
        // that's the approve cap's job.
        $creator = $this->makeUser();
        $this->grant($creator, ['B11.1' => ['view', 'create']]);
        $this->actingAs($creator)->post("/billing/preauths/{$pa->id}/verdict", [
            'verdict' => 'approved', 'amount_approved' => 100,
        ])->assertForbidden();
    }
}
