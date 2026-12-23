<?php

namespace Tests\Feature\Visits;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Patient;
use App\Models\Referral;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\Visit;
use App\Services\VisitService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B3.6 — the referral registry: REF numbers, direction discrimination,
 *  D-9 status machine, visit-link must belong to the patient, and
 *  every read/write is facility-scoped + audited. */
class ReferralTest extends TestCase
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

    protected function grant(User $user, array $caps = ['view']): Role
    {
        $role = new Role;
        $role->forceFill([
            'name' => 'Test Role '.fake()->unique()->numberBetween(1, 9999),
            'data_scope' => 'facility',
            'company_id' => $user->company_id,
        ]);
        $role->save();

        RolePermission::create(array_merge(
            ['role_id' => $role->id, 'page_key' => 'B3.6'],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id])->save();

        return $role;
    }

    protected function patient(User $user, array $overrides = []): Patient
    {
        return Patient::factory()->create(array_merge(
            ['company_id' => $user->company_id, 'branch_id' => $user->branch_id],
            $overrides
        ));
    }

    protected function visit(User $user, ?Patient $patient = null): Visit
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return app(VisitService::class)->checkInWalkIn(
            $patient ?? $this->patient($user), null, 'walk_in', null, $user);
    }

    /** Referral row under the user's tenant — the scope traits fill
     *  company/branch on create, so context must be set first. */
    protected function referral(User $user, ?Patient $patient = null, array $overrides = []): Referral
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return Referral::factory()->create(array_merge(
            ['patient_id' => $patient?->id ?? $this->patient($user)->id],
            $overrides
        ));
    }

    protected function payload(Patient $patient, array $overrides = []): array
    {
        return array_merge([
            'direction' => 'out',
            'patient_id' => $patient->id,
            'facility_name' => 'Muhimbili National Hospital',
            'urgency' => 'urgent',
            'reason' => 'Suspected fracture needs orthopaedic review',
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/visits/referrals')->assertRedirect('/login');
        $this->post('/visits/referrals')->assertRedirect('/login');
    }

    public function test_every_endpoint_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $referral = $this->referral($user, $patient);

        $this->actingAs($user)->get('/visits/referrals')->assertForbidden();
        $this->actingAs($user)->post('/visits/referrals', $this->payload($patient))->assertForbidden();
        $this->actingAs($user)->post("/visits/referrals/{$referral->id}/send")->assertForbidden();
        $this->actingAs($user)->post("/visits/referrals/{$referral->id}/accept")->assertForbidden();
        $this->actingAs($user)->post("/visits/referrals/{$referral->id}/reject")->assertForbidden();
        $this->actingAs($user)->post("/visits/referrals/{$referral->id}/complete")->assertForbidden();
        $this->actingAs($user)->patch("/visits/referrals/{$referral->id}/cancel", ['reason' => 'x'])->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B3.6']);
        $this->assertSame('draft', $referral->fresh()->status);
    }

    public function test_referral_out_created_with_ref_number(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $patient = $this->patient($user);
        $visit = $this->visit($user, $patient);

        $this->actingAs($user)
            ->post('/visits/referrals', $this->payload($patient, ['visit_id' => $visit->id]))
            ->assertRedirect();

        $referral = Referral::first();
        $this->assertSame('REF-000001', $referral->referral_number);
        $this->assertSame('out', $referral->direction);
        $this->assertSame('draft', $referral->status);
        $this->assertSame($visit->id, $referral->visit_id);
        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'B3.6']);
    }

    public function test_referral_in_links_source_facility(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $patient = $this->patient($user);
        $visit = $this->visit($user, $patient);

        $this->actingAs($user)->post('/visits/referrals', $this->payload($patient, [
            'direction' => 'in', 'visit_id' => $visit->id,
            'facility_name' => 'Local Dispensary',
            'reason' => 'Referred for further management',
        ]))->assertRedirect();

        $this->assertDatabaseHas('referrals', [
            'direction' => 'in', 'visit_id' => $visit->id,
            'facility_name' => 'Local Dispensary',
        ]);
    }

    public function test_visit_link_must_belong_to_the_patient(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $patient = $this->patient($user);
        $other = $this->patient($user);
        $foreignVisit = $this->visit($user, $other);

        $this->actingAs($user)
            ->from('/visits/referrals')
            ->post('/visits/referrals', $this->payload($patient, ['visit_id' => $foreignVisit->id]))
            ->assertSessionHasErrors('visit_id');

        $this->assertSame(0, Referral::count());
    }

    public function test_either_referrer_or_facility_name_is_required(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $patient = $this->patient($user);

        $this->actingAs($user)
            ->from('/visits/referrals')
            ->post('/visits/referrals', $this->payload($patient, [
                'facility_name' => '', 'referrer_id' => null,
            ]))
            ->assertSessionHasErrors('facility_name');
    }

    public function test_illegal_status_jump_is_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $patient = $this->patient($user);
        $referral = $this->referral($user, $patient);

        // draft → completed is not a legal hop (D-9).
        $this->actingAs($user)
            ->from('/visits/referrals')
            ->post("/visits/referrals/{$referral->id}/complete")
            ->assertSessionHasErrors('status');

        $this->assertSame('draft', $referral->fresh()->status);
    }

    public function test_full_lifecycle_draft_to_completed(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $patient = $this->patient($user);
        $referral = $this->referral($user, $patient);

        $this->actingAs($user)->post("/visits/referrals/{$referral->id}/send")->assertRedirect();
        $this->assertSame('sent', $referral->fresh()->status);
        $this->assertNotNull($referral->fresh()->sent_at);

        $this->actingAs($user)->post("/visits/referrals/{$referral->id}/accept", ['note' => 'bed available'])
            ->assertRedirect();
        $this->assertSame('accepted', $referral->fresh()->status);
        $this->assertSame('bed available', $referral->fresh()->response_note);

        $this->actingAs($user)->post("/visits/referrals/{$referral->id}/complete", ['note' => 'patient seen 18/12'])
            ->assertRedirect();
        $this->assertSame('completed', $referral->fresh()->status);
        $this->assertSame('patient seen 18/12', $referral->fresh()->response_note);
    }

    public function test_cancel_requires_reason_and_keeps_record(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit', 'void']);
        $patient = $this->patient($user);
        $referral = $this->referral($user, $patient);

        $this->actingAs($user)->patch("/visits/referrals/{$referral->id}/cancel", ['reason' => ''])
            ->assertSessionHasErrors('reason');

        $this->actingAs($user)->patch("/visits/referrals/{$referral->id}/cancel", ['reason' => 'duplicate entry'])
            ->assertRedirect();

        $fresh = $referral->fresh();
        $this->assertSame('cancelled', $fresh->status);
        $this->assertSame('duplicate entry', $fresh->cancellation_reason);
        $this->assertNull($fresh->deleted_at); // D-7 — status, not a delete
    }

    public function test_index_scopes_to_branch_and_shows_stats(): void
    {
        $user = $this->makeUser();
        $this->grant($user);
        $patient = $this->patient($user);

        $mine = $this->referral($user, $patient);

        $otherBranch = Branch::factory()->create(['company_id' => $user->company_id]);
        $foreign = $this->referral($user);
        $foreign->forceFill(['branch_id' => $otherBranch->id])->save();

        $this->actingAs($user)->get('/visits/referrals')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Visits/Referrals')
                ->has('rows', 1)
                ->where('rows.0.referral_number', $mine->referral_number)
                ->where('stats.drafts', 1));
    }

    public function test_open_visits_feed_lists_only_live_encounters(): void
    {
        $user = $this->makeUser();
        $this->grant($user);
        $patient = $this->patient($user);

        TenantContext::set($user->company_id, $user->branch_id);
        $service = app(VisitService::class);

        $dead = $this->visit($user, $patient);
        $service->transition($dead->fresh(), 'cancelled', $user, 'done');
        $live = $this->visit($user, $patient);

        $rows = $this->actingAs($user)
            ->getJson("/visits/referrals/open-visits?patient={$patient->id}")
            ->json('rows');

        $this->assertCount(1, $rows);
        $this->assertSame($live->visit_number, $rows[0]['visit_number']);
    }

    public function test_date_range_bounds_the_register(): void
    {
        $user = $this->makeUser();
        $this->grant($user);

        $old = $this->referral($user);
        $old->forceFill(['created_at' => now()->subDays(10)])->save();
        $recent = $this->referral($user);

        // No range — the register shows both (latest-first).
        $this->actingAs($user)->get('/visits/referrals')
            ->assertInertia(fn ($page) => $page
                ->component('Visits/Referrals')
                ->has('rows', 2));

        // A picked window bounds by referral date; direction survives.
        $this->actingAs($user)->get('/visits/referrals'
            .'?from='.now()->subDays(3)->toDateString()
            .'&to='.now()->toDateString())
            ->assertInertia(fn ($page) => $page
                ->has('rows', 1)
                ->where('rows.0.referral_number', $recent->referral_number)
                ->where('filters.from', now()->subDays(3)->toDateString()));
    }
}
