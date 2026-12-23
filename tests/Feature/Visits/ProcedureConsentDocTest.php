<?php

namespace Tests\Feature\Visits;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Patient;
use App\Models\Procedure;
use App\Models\ProcedureConsentDocument;
use App\Models\ProcedureOrder;
use App\Models\ProcedureOrderItem;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\Visit;
use App\Services\ConsultationService;
use App\Services\VisitService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** B4.11 — scanned consent forms: allow-list uploads onto the private
 *  disk, routed inline opens, soft-delete detach (binary retained),
 *  every binding tenant re-verified (S-7), every verb behind B4.11
 *  caps (Z-1/Z-3) with denied audits (U-2). */
class ProcedureConsentDocTest extends TestCase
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
        $user->unsetRelation('primaryRole');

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

    /** A consent-required ordered item — no billing needed for docs. */
    protected function item(User $user): ProcedureOrderItem
    {
        $visit = $this->consulting($user);
        $proc = Procedure::factory()->create([
            'company_id' => $user->company_id, 'price' => 20000,
            'consent_required' => true,
        ]);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/procedure-orders", [
            'priority' => 'routine',
            'procedures' => [['procedure_id' => $proc->id]],
        ])->assertRedirect();

        return ProcedureOrder::latest('id')->first()->items()->sole();
    }

    protected function jpg(string $name = 'consent-page1.jpg'): UploadedFile
    {
        return UploadedFile::fake()->image($name, 800, 600);
    }

    public function test_upload_stores_the_scan_and_audits(): void
    {
        Storage::fake('local');
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.11' => ['create', 'view']]);
        $item = $this->item($user);

        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/consent-docs", [
            'document' => $this->jpg('signed-form.jpg'),
        ])->assertRedirect();

        $doc = $item->consentDocuments()->sole();
        $this->assertSame('signed-form.jpg', $doc->original_name);
        $this->assertSame($user->id, $doc->uploaded_by);
        Storage::disk('local')->assertExists($doc->path);
        $this->assertDatabaseHas('audit_entries', [
            'module' => 'procedures', 'page_key' => 'B4.11', 'action' => 'create',
        ]);
    }

    public function test_multi_file_batch_uploads(): void
    {
        Storage::fake('local');
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.11' => ['create']]);
        $item = $this->item($user);

        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/consent-docs", [
            'documents' => [$this->jpg('p1.jpg'), $this->jpg('p2.jpg'),
                UploadedFile::fake()->create('p3.pdf', 200, 'application/pdf')],
        ])->assertRedirect();

        $this->assertSame(3, $item->consentDocuments()->count());
    }

    public function test_bad_extension_aborts_the_whole_batch(): void
    {
        Storage::fake('local');
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.11' => ['create']]);
        $item = $this->item($user);

        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/consent-docs", [
            'documents' => [$this->jpg('ok.jpg'),
                UploadedFile::fake()->create('evil.php', 10, 'application/x-php')],
        ])->assertSessionHasErrors('documents');

        $this->assertSame(0, $item->consentDocuments()->count());
    }

    public function test_oversized_file_refused(): void
    {
        Storage::fake('local');
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.11' => ['create']]);
        $item = $this->item($user);

        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/consent-docs", [
            'document' => UploadedFile::fake()->create('huge.pdf', 11000, 'application/pdf'),
        ])->assertSessionHasErrors('document');

        $this->assertSame(0, $item->consentDocuments()->count());
    }

    public function test_download_streams_inline_and_audits(): void
    {
        Storage::fake('local');
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.11' => ['create', 'view']]);
        $item = $this->item($user);

        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/consent-docs", [
            'document' => $this->jpg(),
        ])->assertRedirect();
        $doc = $item->consentDocuments()->sole();

        $response = $this->actingAs($user)->get("/procedure-room/consent-docs/{$doc->id}");
        $response->assertOk();
        $this->assertStringContainsString('inline', (string) $response->headers->get('content-disposition'));
        $this->assertDatabaseHas('audit_entries', [
            'module' => 'procedures', 'page_key' => 'B4.11', 'action' => 'view',
        ]);
    }

    public function test_detach_soft_deletes_keeping_the_binary(): void
    {
        Storage::fake('local');
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.11' => ['create', 'edit']]);
        $item = $this->item($user);

        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/consent-docs", [
            'document' => $this->jpg(),
        ])->assertRedirect();
        $doc = $item->consentDocuments()->sole();

        $this->actingAs($user)->delete("/procedure-room/consent-docs/{$doc->id}")->assertRedirect();

        $this->assertSoftDeleted('procedure_consent_documents', ['id' => $doc->id]);
        Storage::disk('local')->assertExists($doc->path);   // D-7 — evidence retained
        $this->assertDatabaseHas('audit_entries', [
            'module' => 'procedures', 'page_key' => 'B4.11', 'action' => 'delete',
        ]);
    }

    public function test_denied_without_caps_writes_denied_audit(): void
    {
        Storage::fake('local');
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['view']]); // room view only
        $item = $this->item($user);
        $doc = null;

        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/consent-docs", [
            'document' => $this->jpg(),
        ])->assertForbidden();

        // Grant the create cap for the fixture row, then strip B4.11
        // again to deny view + detach.
        $this->grant($user, ['B5.9' => ['create'], 'B4.11' => ['create']]);
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/consent-docs", [
            'document' => $this->jpg(),
        ])->assertRedirect();
        $doc = $item->consentDocuments()->sole();

        $this->grant($user, ['B4.6' => ['view']]); // strip B4.11
        $this->actingAs($user)->get("/procedure-room/consent-docs/{$doc->id}")->assertForbidden();
        $this->actingAs($user)->delete("/procedure-room/consent-docs/{$doc->id}")->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B4.11']);
    }

    public function test_tenant_404s_on_item_and_document(): void
    {
        Storage::fake('local');
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.11' => ['create', 'view', 'edit']]);
        $item = $this->item($user);
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/consent-docs", [
            'document' => $this->jpg(),
        ])->assertRedirect();
        $doc = $item->consentDocuments()->sole();

        $other = $this->makeUser();
        $this->grant($other, ['B4.11' => ['create', 'view', 'edit']]);
        TenantContext::set($other->company_id, $other->branch_id);

        $this->actingAs($other)->post("/procedure-room/items/{$item->id}/consent-docs", [
            'document' => $this->jpg(),
        ])->assertNotFound();
        $this->actingAs($other)->get("/procedure-room/consent-docs/{$doc->id}")->assertNotFound();
        $this->actingAs($other)->delete("/procedure-room/consent-docs/{$doc->id}")->assertNotFound();
    }

    public function test_record_desk_and_worklist_carry_the_doc_list(): void
    {
        Storage::fake('local');
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['view', 'edit'], 'B4.8' => ['view'], 'B4.11' => ['create', 'view']]);
        $item = $this->item($user);
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/consent-docs", [
            'documents' => [$this->jpg('page1.jpg'), $this->jpg('page2.jpg')],
        ])->assertRedirect();

        $this->withoutVite();
        // Worklist row — the count badge (item still `ordered` →
        // unscheduled lane).
        $this->actingAs($user)->get('/procedure-room')
            ->assertInertia(fn ($page) => $page
                ->where('lanes.unscheduled.0.id', $item->id)
                ->where('lanes.unscheduled.0.consent_docs', 2));

        // Record desk renders from `done` — the full doc list.
        $item->forceFill(['status' => 'done'])->save();
        $this->actingAs($user)->get("/procedure-room/items/{$item->id}/record")
            ->assertInertia(fn ($page) => $page
                ->has('consent_docs', 2)
                ->where('consent_docs.0.name', 'page1.jpg'));
    }
}
