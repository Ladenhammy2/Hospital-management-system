<?php

namespace Tests\Feature\Visits;

use App\Models\Branch;
use App\Models\CertificateTemplate;
use App\Models\Company;
use App\Models\Diagnosis;
use App\Models\DiagnosisCode;
use App\Models\MedicalCertificate;
use App\Models\Patient;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\Visit;
use App\Services\ConsultationService;
use App\Services\VisitService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B5.11 — medical certificates / sick notes: pick A5.17 boilerplate
 *  → issue on the encounter (D-2) → print → cancel (D-9). Issued
 *  paperwork is never edited; the dx disclosure freezes at issue. */
class MedicalCertificateTest extends TestCase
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

    protected function certOn(Visit $visit, User $user, array $data = []): MedicalCertificate
    {
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/certificates", array_merge([
            'cert_type' => 'sick_leave',
            'title' => 'Sick Leave Certificate',
            'body' => 'Unfit for duty on medical grounds.',
        ], $data))->assertRedirect();

        return MedicalCertificate::latest('id')->first();
    }

    public function test_endpoints_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $visit = $this->consulting($user);
        TenantContext::set($user->company_id, $user->branch_id);
        $cert = MedicalCertificate::factory()->create([
            'patient_id' => $visit->patient_id, 'visit_id' => $visit->id,
            'encounter_id' => $visit->currentEncounter()->id,
        ]);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/certificates", [
            'cert_type' => 'sick_leave', 'title' => 'x', 'body' => 'x',
        ])->assertForbidden();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/certificates/{$cert->id}/cancel", [
            'reason' => 'x',
        ])->assertForbidden();
        $this->actingAs($user)->get("/certificates/{$cert->id}/print")->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B5.11']);
    }

    public function test_certificate_issued_on_the_encounter(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.11' => ['create']]);
        $visit = $this->consulting($user);
        TenantContext::set($user->company_id, $user->branch_id);

        $tpl = CertificateTemplate::factory()->create(['company_id' => $user->company_id, 'name' => 'Sick Leave']);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/certificates", [
            'certificate_template_id' => $tpl->id,
            'cert_type' => 'sick_leave',
            'title' => 'Sick Leave Certificate',
            'body' => 'Unfit for duty on medical grounds. Advised 3 days rest.',
            'valid_from' => '2026-12-17',
            'valid_to' => '2026-12-20',
        ])->assertRedirect();

        $c = MedicalCertificate::sole();
        $this->assertSame('issued', $c->status);
        $this->assertSame($visit->id, $c->visit_id);
        $this->assertSame($visit->currentEncounter()->id, $c->encounter_id);   // D-2
        $this->assertSame($visit->patient_id, $c->patient_id);
        $this->assertSame($tpl->id, $c->certificate_template_id);
        $this->assertSame($user->id, $c->created_by);                          // C-9
        $this->assertNotNull($c->cert_number);                                 // D-10
        $this->assertSame('2026-12-17', $c->valid_from->toDateString());
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B5.11',
            'record_type' => MedicalCertificate::class,
        ]);
    }

    public function test_type_must_be_legal_and_dates_ordered(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.11' => ['create']]);
        $visit = $this->consulting($user);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/certificates", [
            'cert_type' => 'immortality', 'title' => 'x', 'body' => 'x',
        ])->assertSessionHasErrors('cert_type');

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/certificates", [
            'cert_type' => 'sick_leave', 'title' => 'x', 'body' => 'x',
            'valid_from' => '2026-12-20', 'valid_to' => '2026-12-17',
        ])->assertSessionHasErrors('valid_to');

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/certificates", [
            'cert_type' => 'sick_leave',
        ])->assertSessionHasErrors(['title', 'body']);
    }

    public function test_diagnosis_disclosure_freezes_at_issue(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.11' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $enc = $visit->currentEncounter();
        TenantContext::set($user->company_id, $user->branch_id);

        $dxCode = DiagnosisCode::factory()->create(['company_id' => $user->company_id, 'code' => 'K35.80', 'name' => 'Acute appendicitis']);
        $dx = Diagnosis::factory()->create([
            'encounter_id' => $enc->id, 'diagnosis_code_id' => $dxCode->id, 'entered_by' => $user->id,
        ]);

        $with = $this->certOn($visit, $user, ['attach_diagnoses' => true, 'title' => 'Cert A']);
        $this->assertSame(['K35.80 — Acute appendicitis'], $with->diagnosis_snapshot);

        // Off by default — a certificate shouldn't disclose dx unprompted.
        $without = $this->certOn($visit, $user, ['title' => 'Cert B']);
        $this->assertNull($without->diagnosis_snapshot);

        // Later dx changes can't rewrite the issued disclosure.
        $dx->update(['status' => 'withdrawn']);
        $this->assertSame(['K35.80 — Acute appendicitis'], $with->fresh()->diagnosis_snapshot);
    }

    public function test_cancel_requires_reason_stamps_and_is_terminal(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.11' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $c = $this->certOn($visit, $user);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/certificates/{$c->id}/cancel", [])
            ->assertSessionHasErrors('reason');

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/certificates/{$c->id}/cancel", [
            'reason' => 'issued for wrong duration — reissuing',
        ])->assertRedirect();

        $c->refresh();
        $this->assertSame('cancelled', $c->status);
        $this->assertSame($user->id, $c->cancelled_by);
        $this->assertSame('issued for wrong duration — reissuing', $c->cancellation_reason);

        // Terminal — can't cancel again (D-9).
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/certificates/{$c->id}/cancel", [
            'reason' => 'again',
        ])->assertSessionHasErrors();
    }

    public function test_foreign_company_template_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.11' => ['create']]);
        $visit = $this->consulting($user);

        $foreign = CertificateTemplate::factory()->create([
            'company_id' => Company::factory()->create()->id,
        ]);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/certificates", [
            'certificate_template_id' => $foreign->id,
            'cert_type' => 'sick_leave', 'title' => 'x', 'body' => 'x',
        ])->assertSessionHasErrors('certificate_template_id');
    }

    public function test_closed_encounter_blocks_issuing(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.11' => ['create']]);
        $visit = $this->consulting($user);
        $visit->currentEncounter()->update(['ended_at' => now()]);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/certificates", [
            'cert_type' => 'sick_leave', 'title' => 'x', 'body' => 'x',
        ])->assertSessionHasErrors('certificate');
    }

    public function test_certificate_from_another_visit_404(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.11' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $other = $this->consulting($user);

        $foreign = $this->certOn($other, $user);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/certificates/{$foreign->id}/cancel", [
            'reason' => 'x',
        ])->assertNotFound();
    }

    public function test_cross_branch_certificate_is_invisible(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.11' => ['edit', 'view']]);
        $other = $this->makeUser(); // different branch, same TEST company
        $this->grant($other, ['B5.11' => ['create']]);

        $visit = $this->consulting($other);
        $foreign = $this->certOn($visit, $other);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/certificates/{$foreign->id}/cancel", [
            'reason' => 'x',
        ])->assertNotFound();
        $this->actingAs($user)->get("/certificates/{$foreign->id}/print")
            ->assertNotFound();
    }

    public function test_print_renders_and_audits_the_view(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.11' => ['create', 'view', 'edit']]);
        $visit = $this->consulting($user);
        TenantContext::set($user->company_id, $user->branch_id);

        Diagnosis::factory()->create([
            'encounter_id' => $visit->currentEncounter()->id,
            'diagnosis_code_id' => DiagnosisCode::factory()->create(['company_id' => $user->company_id, 'code' => 'K35.80'])->id,
            'entered_by' => $user->id,
        ]);
        $c = $this->certOn($visit, $user, [
            'attach_diagnoses' => true,
            'valid_from' => '2026-12-17', 'valid_to' => '2026-12-20',
        ]);

        $this->actingAs($user)->get("/certificates/{$c->id}/print")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Certificates/Print')
                ->where('certificate.number', $c->cert_number)
                ->where('certificate.status', 'issued')
                ->where('certificate.type', 'Sick Leave')
                ->where('certificate.diagnoses', fn ($d) => count($d) === 1)
                ->has('patient.mrn'));

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'view', 'page_key' => 'B5.11',
            'record_type' => MedicalCertificate::class,
        ]);
    }

    public function test_chart_payload_carries_the_certificates(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.2' => ['view'], 'B5.11' => ['create', 'view', 'edit']]);
        $visit = $this->consulting($user);
        $c = $this->certOn($visit, $user, [
            'valid_from' => '2026-12-17', 'valid_to' => '2026-12-20',
        ]);

        $this->actingAs($user)->get("/visits/{$visit->id}/consult")
            ->assertInertia(fn ($page) => $page
                ->has('encounter.certificates', 1)
                ->where('encounter.certificates.0.status', 'issued')
                ->where('encounter.certificates.0.type', 'Sick Leave')
                ->where('encounter.certificates.0.number', $c->cert_number));
    }
}
