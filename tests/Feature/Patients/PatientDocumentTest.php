<?php

namespace Tests\Feature\Patients;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Patient;
use App\Models\PatientDocument;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** B1.7 — photo & documents: gated private-file serving, upload
 *  validation, IDOR guards, soft-delete and audit. */
class PatientDocumentTest extends TestCase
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
            ['role_id' => $role->id, 'page_key' => 'B1.7'],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id])->save();

        return $role;
    }

    protected function makePatient(User $user, array $overrides = []): Patient
    {
        return Patient::factory()->create(array_merge([
            'company_id' => $user->company_id,
            'branch_id' => $user->branch_id,
        ], $overrides));
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $user = $this->makeUser();
        $p = $this->makePatient($user);

        $this->get("/patients/{$p->id}/photo")->assertRedirect('/login');
        $this->get("/patients/{$p->id}/documents")->assertRedirect('/login');
        $this->post("/patients/{$p->id}/documents", [])->assertRedirect('/login');
        $this->delete("/patients/{$p->id}/documents/1")->assertRedirect('/login');
    }

    public function test_capabilities_are_denied_and_audited(): void
    {
        $user = $this->makeUser();
        $p = $this->makePatient($user);

        $this->actingAs($user)->get("/patients/{$p->id}/photo")->assertForbidden();
        $this->actingAs($user)->get("/patients/{$p->id}/documents")->assertForbidden();
        $this->actingAs($user)->post("/patients/{$p->id}/documents", [
            'file' => UploadedFile::fake()->create('x.pdf'), 'doc_type' => 'other', 'title' => 'X',
        ])->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B1.7']);
    }

    public function test_photo_serves_only_to_permitted_users(): void
    {
        Storage::fake('private');
        $user = $this->makeUser();
        $this->grant($user, ['view']);

        $patient = $this->makePatient($user, ['photo_path' => 'patient-photos/p.jpg']);
        Storage::disk('private')->put('patient-photos/p.jpg', 'img-bytes');

        // No photo → 404; with photo → streamed bytes.
        $this->actingAs($user)->get("/patients/{$this->makePatient($user)->id}/photo")->assertNotFound();
        $res = $this->actingAs($user)->get("/patients/{$patient->id}/photo")->assertOk();
        $this->assertSame('img-bytes', $res->streamedContent());
    }

    public function test_photo_is_out_of_scope_for_other_facility_users(): void
    {
        Storage::fake('private');
        $user = $this->makeUser();
        $this->grant($user, ['view']);

        $other = Patient::factory()->create([
            'company_id' => $user->company_id,
            'branch_id' => Branch::factory()->create(['company_id' => $user->company_id])->id,
            'photo_path' => 'patient-photos/p.jpg',
        ]);

        // S-5 — out-of-scope patient → 404, not forbidden.
        $this->actingAs($user)->get("/patients/{$other->id}/photo")->assertNotFound();
        $this->actingAs($user)->get("/patients/{$other->id}/documents")->assertNotFound();
    }

    public function test_document_upload_stores_privately_and_audits(): void
    {
        Storage::fake('private');
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $p = $this->makePatient($user);

        $this->actingAs($user)->post("/patients/{$p->id}/documents", [
            'file' => UploadedFile::fake()->create('id-card.pdf', 100, 'application/pdf'),
            'doc_type' => 'id_copy',
            'title' => 'National ID front',
            'notes' => 'verified at reception',
        ])->assertSessionHasNoErrors();

        $doc = PatientDocument::withoutGlobalScopes()->firstOrFail();
        $this->assertSame($p->id, $doc->patient_id);
        $this->assertSame('id_copy', $doc->doc_type);
        $this->assertSame('National ID front', $doc->title);
        $this->assertSame($user->id, $doc->uploaded_by);
        $this->assertSame($user->branch_id, $doc->branch_id); // S-2 — server-derived
        Storage::disk('private')->assertExists($doc->path);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B1.7', 'record_id' => $doc->id,
        ]);
    }

    public function test_upload_rejects_disallowed_types_and_bad_doc_type(): void
    {
        Storage::fake('private');
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $p = $this->makePatient($user);

        // Executable extension — never reaches the disk (V-7).
        $this->actingAs($user)->post("/patients/{$p->id}/documents", [
            'file' => UploadedFile::fake()->create('evil.exe', 10),
            'doc_type' => 'other', 'title' => 'Bad',
        ])->assertSessionHasErrors('file');

        // Spoofed content — extension says pdf, the real bytes are text.
        // (Laravel's fake() guesses MIME from the name; a real temp file
        // exercises the content sniffer.)
        $tmp = tempnam(sys_get_temp_dir(), 'doc').'.pdf';
        file_put_contents($tmp, 'plain text, not pdf');
        $this->actingAs($user)->post("/patients/{$p->id}/documents", [
            'file' => new UploadedFile($tmp, 'fake.pdf', null, null, true),
            'doc_type' => 'other', 'title' => 'Fake',
        ])->assertSessionHasErrors('file');
        @unlink($tmp);

        // Unknown doc_type enum value.
        $this->actingAs($user)->post("/patients/{$p->id}/documents", [
            'file' => UploadedFile::fake()->image('ok.png'),
            'doc_type' => 'nonsense', 'title' => 'X',
        ])->assertSessionHasErrors('doc_type');

        $this->assertSame(0, PatientDocument::withoutGlobalScopes()->count());
    }

    public function test_download_is_gated_scoped_and_audited(): void
    {
        Storage::fake('private');
        $user = $this->makeUser();
        $this->grant($user, ['view']);
        $p = $this->makePatient($user);

        Storage::disk('private')->put('patient-documents/doc.pdf', '%PDF-bytes');
        $doc = PatientDocument::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_id' => $p->id, 'path' => 'patient-documents/doc.pdf',
        ]);

        // Own patient → bytes out + audited read (U-2).
        $res = $this->actingAs($user)->get("/patients/{$p->id}/documents/{$doc->id}")->assertOk();
        $this->assertSame('%PDF-bytes', $res->streamedContent());
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'view', 'page_key' => 'B1.7', 'record_id' => $doc->id,
        ]);

        // IDOR: the same document under a DIFFERENT patient id → 404.
        $other = $this->makePatient($user);
        $this->actingAs($user)->get("/patients/{$other->id}/documents/{$doc->id}")->assertNotFound();
    }

    public function test_delete_soft_deletes_keeps_file_and_audits(): void
    {
        Storage::fake('private');
        $user = $this->makeUser();
        $this->grant($user, ['view', 'void']);
        $p = $this->makePatient($user);

        Storage::disk('private')->put('patient-documents/doc.pdf', 'bytes');
        $doc = PatientDocument::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_id' => $p->id, 'path' => 'patient-documents/doc.pdf',
        ]);

        $this->actingAs($user)->delete("/patients/{$p->id}/documents/{$doc->id}")
            ->assertSessionHasNoErrors();

        $this->assertSoftDeleted('patient_documents', ['id' => $doc->id]);
        Storage::disk('private')->assertExists('patient-documents/doc.pdf'); // retained (D-7)
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'delete', 'page_key' => 'B1.7', 'record_id' => $doc->id,
        ]);
    }

    public function test_photo_replace_updates_patient_and_removes_old_file(): void
    {
        Storage::fake('private');
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);

        Storage::disk('private')->put('patient-photos/old.jpg', 'old');
        $p = $this->makePatient($user, ['photo_path' => 'patient-photos/old.jpg']);

        $this->actingAs($user)->post("/patients/{$p->id}/photo", [
            'photo' => UploadedFile::fake()->image('new.jpg'),
        ])->assertSessionHasNoErrors();

        $p->refresh();
        $this->assertNotSame('patient-photos/old.jpg', $p->photo_path);
        Storage::disk('private')->assertExists($p->photo_path);
        Storage::disk('private')->assertMissing('patient-photos/old.jpg');
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'B1.7', 'record_id' => $p->id,
        ]);
    }

    public function test_patient_with_documents_cannot_be_deleted(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'void']);
        $p = $this->makePatient($user);
        PatientDocument::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_id' => $p->id,
        ]);

        // D-7 — referenced record: the delete route refuses (needs B1.3.void,
        // granted via a second role row for that page).
        RolePermission::create(array_merge(
            ['role_id' => $user->primary_role_id, 'page_key' => 'B1.3'],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => $c === 'void'])->all()
        ));

        $this->actingAs($user)->delete("/patients/{$p->id}")
            ->assertSessionHasErrors('delete');
        $this->assertNull($p->fresh()->deleted_at);
    }
}
