<?php

namespace Tests\Feature\Visits;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Diagnosis;
use App\Models\DiagnosisCode;
use App\Models\Patient;
use App\Models\Referral;
use App\Models\ReferralReason;
use App\Models\Referrer;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Specialty;
use App\Models\User;
use App\Models\Visit;
use App\Services\ConsultationService;
use App\Services\VisitService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B5.10 — referral letters: compose → send → print on the open
 *  encounter (D-2). The letter links the A5.14 reason + A4.16
 *  destination + A3.3 specialty; sending freezes the dx snapshot so
 *  the issued document reprints identically; cancels go through the
 *  D-9 machine; B3.6 owns the response tracker. */
class ReferralLetterTest extends TestCase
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

    protected function consulting(User $user): Visit
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $service = app(VisitService::class);

        $visit = $service->checkInWalkIn(
            Patient::factory()->create([
                'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            ]), null, 'walk_in', 'test complaint', $user);

        $t = $this->callAtReception($visit, $user);
        $service->call($t, $user);
        $service->start($t->fresh(), $user);
        $service->complete($t->fresh(), $user);

        app(ConsultationService::class)
            ->startConsultation($visit->fresh()->currentToken('consultation'), $user);

        return $visit->fresh();
    }

    protected function letterOn(Visit $visit, User $user, array $data = []): Referral
    {
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/referral-letters", array_merge([
            'urgency' => 'routine',
            'reason' => 'Further management',
        ], $data))->assertRedirect();

        return Referral::latest('id')->first();
    }

    public function test_endpoints_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $visit = $this->consulting($user);
        TenantContext::set($user->company_id, $user->branch_id);
        $referral = Referral::factory()->create([
            'direction' => 'out', 'patient_id' => $visit->patient_id, 'visit_id' => $visit->id,
        ]);

        $this->actingAs($user)->get('/referrers/search?q=hosp')->assertForbidden();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/referral-letters", [
            'urgency' => 'routine', 'reason' => 'x',
        ])->assertForbidden();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/referral-letters/{$referral->id}/send")
            ->assertForbidden();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/referral-letters/{$referral->id}/cancel", [
            'reason' => 'x',
        ])->assertForbidden();
        $this->actingAs($user)->get("/referral-letters/{$referral->id}/print")->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B5.10']);
    }

    public function test_referrer_feed_scoped_active_and_matching(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.10' => ['view']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $hit = Referrer::factory()->create(['company_id' => $user->company_id, 'name' => 'Juba Teaching Hospital']);
        Referrer::factory()->create(['company_id' => $user->company_id, 'name' => 'Bentiu Clinic']);
        Referrer::factory()->create(['company_id' => $user->company_id, 'name' => 'Juba Retired', 'active' => false]);

        $this->actingAs($user)->get('/referrers/search?q=juba')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $hit->id);

        $this->actingAs($user)->get('/referrers/search?q=x')->assertJsonCount(0);
    }

    public function test_letter_created_as_draft_on_the_encounter(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.10' => ['create']]);
        $visit = $this->consulting($user);
        TenantContext::set($user->company_id, $user->branch_id);

        $dest = Referrer::factory()->create(['company_id' => $user->company_id, 'name' => 'Juba Teaching Hospital']);
        $spec = Specialty::factory()->create(['company_id' => $user->company_id]);
        $reason = ReferralReason::factory()->create(['company_id' => $user->company_id, 'name' => 'Surgical evaluation']);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/referral-letters", [
            'referrer_id' => $dest->id,
            'specialty_id' => $spec->id,
            'urgency' => 'urgent',
            'referral_reason_id' => $reason->id,
            'reason' => 'appendicitis on US — needs a surgeon',
            'clinical_summary' => 'RIF pain + rebound, WCC high, free fluid on scan.',
        ])->assertRedirect();

        $r = Referral::sole();
        $this->assertSame('out', $r->direction);
        $this->assertSame('draft', $r->status);
        $this->assertSame($visit->id, $r->visit_id);
        $this->assertSame($visit->currentEncounter()->id, $r->encounter_id);   // D-2
        $this->assertSame($visit->patient_id, $r->patient_id);
        $this->assertSame($dest->id, $r->referrer_id);
        $this->assertSame($spec->id, $r->specialty_id);
        $this->assertSame('urgent', $r->urgency);
        $this->assertSame($reason->id, $r->referral_reason_id);
        $this->assertNotNull($r->referral_number);                             // D-10

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B5.10',
            'record_type' => Referral::class,
        ]);
    }

    public function test_destination_and_reason_both_required_one_way_or_other(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.10' => ['create']]);
        $visit = $this->consulting($user);

        // Neither destination → fail.
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/referral-letters", [
            'urgency' => 'routine', 'reason' => 'x',
        ])->assertSessionHasErrors('facility_name');

        // Free-text destination works.
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/referral-letters", [
            'urgency' => 'routine', 'facility_name' => 'Bentiu State Hospital', 'reason' => 'x',
        ])->assertRedirect();
        $this->assertSame('Bentiu State Hospital', Referral::sole()->facility_name);

        // Neither reason → fail.
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/referral-letters", [
            'urgency' => 'routine', 'facility_name' => 'X Hospital',
        ])->assertSessionHasErrors('reason');
    }

    public function test_send_freezes_the_diagnosis_snapshot(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.10' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $enc = $visit->currentEncounter();
        TenantContext::set($user->company_id, $user->branch_id);

        $dxCode = DiagnosisCode::factory()->create(['company_id' => $user->company_id, 'code' => 'K35.80', 'name' => 'Acute appendicitis']);
        $dx = Diagnosis::factory()->create([
            'encounter_id' => $enc->id, 'diagnosis_code_id' => $dxCode->id, 'entered_by' => $user->id,
        ]);
        $r = $this->letterOn($visit, $user, ['facility_name' => 'Juba Teaching Hospital']);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/referral-letters/{$r->id}/send")
            ->assertRedirect();

        $r->refresh();
        $this->assertSame('sent', $r->status);
        $this->assertNotNull($r->sent_at);
        $this->assertSame(['K35.80 — Acute appendicitis'], $r->diagnosis_snapshot);

        // A sent letter can't send again (D-9).
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/referral-letters/{$r->id}/send")
            ->assertSessionHasErrors();

        // The diagnosis changing later doesn't rewrite a sent letter.
        $dx->update(['status' => 'withdrawn']);
        $this->assertSame(['K35.80 — Acute appendicitis'], $r->fresh()->diagnosis_snapshot);
    }

    public function test_cancel_requires_reason_and_stamps(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.10' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $r = $this->letterOn($visit, $user, ['facility_name' => 'Juba Teaching Hospital']);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/referral-letters/{$r->id}/cancel", [])
            ->assertSessionHasErrors('reason');

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/referral-letters/{$r->id}/cancel", [
            'reason' => 'patient self-referred to a nearer facility',
        ])->assertRedirect();

        $r->refresh();
        $this->assertSame('cancelled', $r->status);
        $this->assertSame($user->id, $r->cancelled_by);
        $this->assertSame('patient self-referred to a nearer facility', $r->cancellation_reason);

        // Terminal — no re-send, no re-cancel (D-9).
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/referral-letters/{$r->id}/send")
            ->assertSessionHasErrors();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/referral-letters/{$r->id}/cancel", [
            'reason' => 'x',
        ])->assertSessionHasErrors();
    }

    public function test_foreign_company_and_inactive_targets_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.10' => ['create']]);
        $visit = $this->consulting($user);

        $foreignCompany = Company::factory()->create();
        $foreignReferrer = Referrer::factory()->create(['company_id' => $foreignCompany->id]);
        $foreignReason = ReferralReason::factory()->create(['company_id' => $foreignCompany->id]);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/referral-letters", [
            'referrer_id' => $foreignReferrer->id,
            'urgency' => 'routine', 'reason' => 'x',
        ])->assertSessionHasErrors('referrer_id');

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/referral-letters", [
            'facility_name' => 'X',
            'urgency' => 'routine', 'referral_reason_id' => $foreignReason->id,
        ])->assertSessionHasErrors('referral_reason_id');
    }

    public function test_closed_encounter_freezes_letters(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.10' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $r = $this->letterOn($visit, $user, ['facility_name' => 'Juba Teaching Hospital']);

        $visit->currentEncounter()->update(['ended_at' => now()]);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/referral-letters", [
            'urgency' => 'routine', 'facility_name' => 'X', 'reason' => 'x',
        ])->assertSessionHasErrors('referral');
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/referral-letters/{$r->id}/send")
            ->assertSessionHasErrors('referral');
    }

    public function test_letter_from_another_visit_404(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.10' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $otherVisit = $this->consulting($user);

        $foreign = $this->letterOn($otherVisit, $user, ['facility_name' => 'X Hospital']);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/referral-letters/{$foreign->id}/send")
            ->assertNotFound();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/referral-letters/{$foreign->id}/cancel", [
            'reason' => 'x',
        ])->assertNotFound();
    }

    public function test_cross_branch_letter_is_invisible(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.10' => ['edit']]);
        $other = $this->makeUser(); // different branch, same TEST company
        $this->grant($other, ['B5.10' => ['create']]);

        $visit = $this->consulting($other);
        $foreign = $this->letterOn($visit, $other, ['facility_name' => 'X Hospital']);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/referral-letters/{$foreign->id}/send")
            ->assertNotFound();
        $this->actingAs($user)->get("/referral-letters/{$foreign->id}/print")
            ->assertNotFound();
    }

    public function test_inbound_referral_cannot_be_touched_or_printed(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.10' => ['view', 'edit']]);
        $visit = $this->consulting($user);
        TenantContext::set($user->company_id, $user->branch_id);

        $inbound = Referral::factory()->create([
            'direction' => 'in', 'patient_id' => $visit->patient_id, 'visit_id' => $visit->id,
            'status' => 'sent',
        ]);

        $this->actingAs($user)->get("/referral-letters/{$inbound->id}/print")->assertNotFound();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/referral-letters/{$inbound->id}/cancel", [
            'reason' => 'x',
        ])->assertNotFound();
    }

    public function test_print_renders_the_letter_and_audits_the_view(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.10' => ['create', 'edit', 'view']]);
        $visit = $this->consulting($user);
        TenantContext::set($user->company_id, $user->branch_id);

        $dx = Diagnosis::factory()->create([
            'encounter_id' => $visit->currentEncounter()->id,
            'diagnosis_code_id' => DiagnosisCode::factory()->create(['company_id' => $user->company_id, 'code' => 'K35.80'])->id,
            'entered_by' => $user->id,
        ]);
        $r = $this->letterOn($visit, $user, [
            'facility_name' => 'Juba Teaching Hospital',
            'clinical_summary' => 'RIF pain + rebound.',
        ]);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/referral-letters/{$r->id}/send");

        $this->actingAs($user)->get("/referral-letters/{$r->id}/print")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Referrals/Print')
                ->where('letter.number', $r->referral_number)
                ->where('letter.status', 'sent')
                ->where('letter.to', 'Juba Teaching Hospital')
                ->where('letter.diagnoses', fn ($dxs) => count($dxs) === 1)
                ->has('patient.mrn'));

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'view', 'page_key' => 'B5.10',
            'record_type' => Referral::class,
        ]);
    }

    public function test_chart_payload_carries_the_letters(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.2' => ['view'], 'B5.10' => ['create', 'view', 'edit']]);
        $visit = $this->consulting($user);
        $r = $this->letterOn($visit, $user, [
            'facility_name' => 'Juba Teaching Hospital', 'urgency' => 'urgent',
        ]);

        $this->actingAs($user)->get("/visits/{$visit->id}/consult")
            ->assertInertia(fn ($page) => $page
                ->has('encounter.referral_letters', 1)
                ->where('encounter.referral_letters.0.status', 'draft')
                ->where('encounter.referral_letters.0.urgency', 'urgent')
                ->where('encounter.referral_letters.0.to', 'Juba Teaching Hospital'));
    }
}
