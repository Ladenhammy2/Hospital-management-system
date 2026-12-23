<?php

namespace Tests\Feature\Billing;

use App\Models\Branch;
use App\Models\Company;
use App\Models\InsuranceClaim;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Patient;
use App\Models\PatientSponsor;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Sponsor;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B9.12 — Later Billing: sponsor-papered bills queue on their own
 *  desk, GROUPED per patient coverage (one row per patient_sponsor
 *  link) and settling through ONE claim paper per group (B9.4). */
class LaterBillingTest extends TestCase
{
    use RefreshDatabase;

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

    protected function sponsorLink(User $user, Patient $patient, string $name = 'Acme Corporation'): PatientSponsor
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $sponsor = Sponsor::create([
            'code' => 'SP'.fake()->unique()->numberBetween(10, 99), 'name' => $name,
            'sponsor_type' => 'employer', 'active' => true, 'display_order' => 0,
        ]);

        return PatientSponsor::create([
            'patient_id' => $patient->id, 'sponsor_id' => $sponsor->id,
            'member_no' => 'EMP-4471', 'is_primary' => true,
        ]);
    }

    /** An invoice — $link turns it sponsor-papered (B9.5). */
    protected function invoice(User $user, float $total, ?PatientSponsor $link = null,
        ?Patient $patient = null, string $status = 'unpaid'): Invoice
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $patient ??= Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);

        $invoice = Invoice::create([
            'patient_id' => $patient->id,
            'invoice_number' => 'INV-T'.str_pad((string) fake()->unique()->numberBetween(1, 99999), 5, '0', STR_PAD_LEFT),
            'status' => $status,
            'payer' => $link ? 'sponsor' : 'patient',
            'patient_sponsor_id' => $link?->id,
            'total' => $total,
            'paid_total' => 0,
            'source_type' => 'manual',
        ]);
        InvoiceItem::create([
            'invoice_id' => $invoice->id, 'description' => 'Charge line',
            'quantity' => 1, 'unit_price' => $total, 'total' => $total,
        ]);

        return $invoice;
    }

    /** The desk folds a patient's sponsor bills into ONE row per
     *  coverage — self-pay invoices never appear here at all. */
    public function test_desk_groups_bills_per_coverage(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.12' => ['view']]);
        $patient = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        $link = $this->sponsorLink($user, $patient);

        $a = $this->invoice($user, 500, $link, $patient);
        $b = $this->invoice($user, 300, $link, $patient);
        $this->invoice($user, 200, null, $patient);          // self-pay — excluded
        $this->invoice($user, 400, $link, $patient, 'paid'); // settled — not 'open'

        $this->actingAs($user)->get('/billing/later-billing')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('rows', 1)
                ->where('rows.0.key', $link->id)
                ->where('rows.0.sponsor', 'Acme Corporation')
                ->where('rows.0.member_no', 'EMP-4471')
                ->where('rows.0.count', 2)
                ->where('rows.0.billed', 800)
                ->where('rows.0.due', 800)
                ->where('rows.0.unclaimed', 2)
                ->where('rows.0.claim', null)
                ->has('rows.0.invoices', 2)
                ->where('stats.open', 2)
                ->where('stats.unclaimed', 2)
            );
    }

    /** ONE claim paper covers the group's whole unclaimed set — bills
     *  attach to it (insurance_claim_id) and the amount is the set sum,
     *  re-derived at submission. */
    public function test_group_claim_covers_whole_set_as_one_paper(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.12' => ['view'], 'B9.4' => ['view', 'create', 'edit']]);
        $patient = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        $link = $this->sponsorLink($user, $patient);
        $a = $this->invoice($user, 500, $link, $patient);
        $b = $this->invoice($user, 300, $link, $patient);

        $this->actingAs($user)->post("/billing/later-billing/{$link->id}/claim")
            ->assertSessionHas('success');

        $claim = InsuranceClaim::sole();
        $this->assertSame('draft', $claim->status);
        $this->assertEquals(800.0, (float) $claim->amount);
        $this->assertSame($link->id, $claim->patient_sponsor_id);
        $this->assertSame($patient->id, $claim->patient_id);
        $this->assertSame($claim->id, $a->fresh()->insurance_claim_id);
        $this->assertSame($claim->id, $b->fresh()->insurance_claim_id);
        $this->assertSame(2, $claim->invoices()->count());

        // The desk row now carries the draft + no unclaimed bills.
        $this->actingAs($user)->get('/billing/later-billing')
            ->assertInertia(fn ($page) => $page
                ->where('rows.0.claim.number', $claim->claim_number)
                ->where('rows.0.claim.status', 'draft')
                ->where('rows.0.unclaimed', 0)
            );

        $this->actingAs($user)->post("/billing/claims/{$claim->id}/submit")
            ->assertSessionHas('success');
        $this->assertSame('submitted', $claim->fresh()->status);
        $this->assertEquals(800.0, (float) $claim->fresh()->amount);
    }

    /** A second batch on the same coverage mints a SECOND claim — the
     *  already-claimed bills are locked, the new ones go on new paper. */
    public function test_new_bills_after_claim_mint_their_own_paper(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.12' => ['view'], 'B9.4' => ['view', 'create', 'edit']]);
        $patient = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        $link = $this->sponsorLink($user, $patient);
        $this->invoice($user, 500, $link, $patient);

        $this->actingAs($user)->post("/billing/later-billing/{$link->id}/claim");
        $first = InsuranceClaim::sole();

        // Later bill on the same coverage → own claim paper.
        $b = $this->invoice($user, 200, $link, $patient);
        $this->actingAs($user)->post("/billing/later-billing/{$link->id}/claim");
        $second = InsuranceClaim::orderByDesc('id')->first();

        $this->assertNotSame($first->id, $second->id);
        $this->assertEquals(200.0, (float) $second->amount);
        $this->assertSame($second->id, $b->fresh()->insurance_claim_id);
        $this->assertSame(1, $second->invoices()->count());
    }

    /** Mixed coverage can't ride one paper. */
    public function test_claim_set_must_share_one_coverage(): void
    {
        $user = $this->makeUser();
        $patient = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        $acme = $this->sponsorLink($user, $patient, 'Acme Corporation');
        $beta = $this->sponsorLink($user, $patient, 'Beta Insurance');
        $a = $this->invoice($user, 500, $acme, $patient);
        $b = $this->invoice($user, 300, $beta, $patient);

        try {
            app(\App\Services\ChargeService::class)
                ->prepareClaim([$a->id, $b->id], null, $user);
            $this->fail('claim prepared over mixed coverage');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('invoices', $e->errors());
        }
        $this->assertSame(0, InsuranceClaim::count());
    }

    /** The consolidated statement page shows the coverage's bills and
     *  its claims history. */
    public function test_group_detail_page(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.12' => ['view'], 'B9.4' => ['view', 'create', 'edit']]);
        $patient = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        $link = $this->sponsorLink($user, $patient);
        $this->invoice($user, 500, $link, $patient);
        $this->invoice($user, 300, $link, $patient);
        $this->actingAs($user)->post("/billing/later-billing/{$link->id}/claim");
        $claim = InsuranceClaim::sole();

        $this->actingAs($user)->get("/billing/later-billing/{$link->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('coverage.sponsor', 'Acme Corporation')
                ->where('patient.mrn', $patient->mrn)
                ->has('invoices', 2)
                ->has('claims', 1)
                ->where('claims.0.number', $claim->claim_number)
                ->where('unclaimed', 0)
            );
    }

    /** Sponsor filter narrows the desk to one payer's groups. */
    public function test_sponsor_filter(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.12' => ['view']]);
        $patient = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        $acme = $this->sponsorLink($user, $patient, 'Acme Corporation');
        $other = $this->sponsorLink($user, $patient, 'Beta Insurance');

        $this->invoice($user, 500, $acme, $patient);
        $this->invoice($user, 700, $other, $patient);

        $this->actingAs($user)->get('/billing/later-billing?sponsor='.$acme->sponsor_id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('rows', 1)
                ->where('rows.0.sponsor', 'Acme Corporation')
            );
    }

    /** Deny by default: no B9.12 grant, no desk — plus a denied audit. */
    public function test_requires_permission(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user)->get('/billing/later-billing')->assertForbidden();
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B9.12']);
    }
}
