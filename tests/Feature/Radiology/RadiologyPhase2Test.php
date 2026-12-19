<?php

namespace Tests\Feature\Radiology;

use App\Models\Branch;
use App\Models\Company;
use App\Models\ImagingModality;
use App\Models\ImagingOrder;
use App\Models\ImagingOrderItem;
use App\Models\ImagingRoom;
use App\Models\ImagingTest;
use App\Models\IntegrationKey;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Services\ImagingReportService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Radiology phase-2 — S-9 modality scoping (desk verbs only),
 *  room/resource booking with overlap windows, the contrast
 *  pre-checklist gate on `perform`, and the PACS link (manual
 *  B7.4 verb + `pacs`-scope integration endpoint). */
class RadiologyPhase2Test extends TestCase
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

    protected function grant(User $user, array $grants, bool $system = false): Role
    {
        $role = new Role;
        $role->forceFill([
            'name' => 'Test Role '.fake()->unique()->numberBetween(1, 9999),
            'data_scope' => 'facility',
            'company_id' => $user->company_id,
            'is_system' => $system,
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

    protected function orderedItem(User $user, array $testOver = [], array $itemOver = []): ImagingOrderItem
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return ImagingOrderItem::factory()->create(array_merge([
            'imaging_order_id' => ImagingOrder::factory()->create([
                'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
                'ordered_by' => $user->id,
            ])->id,
            'imaging_test_id' => ImagingTest::factory()->create(array_merge(
                ['company_id' => $user->company_id], $testOver))->id,
        ], $itemOver));
    }

    protected function modality(User $user, string $name = 'CT'): ImagingModality
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return ImagingModality::factory()->create([
            'company_id' => $user->company_id, 'name' => $name]);
    }

    protected function room(User $user, array $over = []): ImagingRoom
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return ImagingRoom::create(array_merge([
            'code' => 'RM-'.fake()->unique()->numberBetween(10, 9999),
            'name' => 'Room '.fake()->unique()->numberBetween(10, 9999),
            'active' => true,
            'display_order' => 1,
        ], $over));
    }

    protected function service(): ImagingReportService
    {
        return app(ImagingReportService::class);
    }

    // ---------- S-9 modality scoping ----------

    public function test_scoping_stays_dormant_until_the_first_assignment(): void
    {
        $desk = $this->makeUser();
        $this->grant($desk, ['B7.2' => ['edit']]);
        $modality = $this->modality($desk);
        $item = $this->orderedItem($desk, ['imaging_modality_id' => $modality->id]);

        // Nobody is assigned to anything → phase-1 behaviour holds.
        $this->service()->schedule($item, '+2 hours', $desk);
        $this->assertSame('scheduled', $item->fresh()->status);
    }

    public function test_desk_verbs_deny_an_unassigned_modality_and_audit_it(): void
    {
        $desk = $this->makeUser();
        $this->grant($desk, ['B7.1' => ['view'], 'B7.2' => ['edit']]);
        $ct = $this->modality($desk, 'CT');
        $xray = $this->modality($desk, 'X-ray');

        // Arm the scope: the desk clerk is assigned to CT only.
        $desk->assignedModalities()->sync([$ct->id]);

        $ctItem = $this->orderedItem($desk, ['imaging_modality_id' => $ct->id]);
        $xrayItem = $this->orderedItem($desk, ['imaging_modality_id' => $xray->id]);

        // CT flows; X-ray is refused on schedule AND perform, each audited.
        $this->service()->schedule($ctItem, '+2 hours', $desk);
        $this->assertSame('scheduled', $ctItem->fresh()->status);

        $this->actingAs($desk)->post("/radiology/items/{$xrayItem->id}/schedule", [
            'scheduled_for' => '+2 hours',
        ])->assertSessionHasErrors('item');
        $this->actingAs($desk)->post("/radiology/items/{$xrayItem->id}/perform")
            ->assertSessionHasErrors('item');
        $this->assertSame('ordered', $xrayItem->fresh()->status);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied', 'page_key' => 'B7.2',
            'record_type' => ImagingOrderItem::class,
            'record_id' => $xrayItem->id,
        ]);
    }

    public function test_a_record_wide_role_bypasses_modality_scope(): void
    {
        $desk = $this->makeUser();
        $this->grant($desk, ['B7.2' => ['edit']], system: true);
        $xray = $this->modality($desk, 'X-ray');

        // Scope armed by someone else's assignment — the system role still acts.
        $this->makeUser()->assignedModalities()->sync([$xray->id]);

        $item = $this->orderedItem($desk, ['imaging_modality_id' => $xray->id]);
        $this->service()->schedule($item, '+1 hour', $desk);
        $this->assertSame('scheduled', $item->fresh()->status);
    }

    public function test_dictation_is_not_modality_scoped(): void
    {
        $desk = $this->makeUser();
        $dictator = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $dictator->forceFill(['company_id' => $desk->company_id, 'branch_id' => $desk->branch_id])->save();
        $this->grant($dictator, ['B7.3' => ['view', 'create']]);

        $ct = $this->modality($desk, 'CT');
        // Scope armed — the dictator is assigned to nothing.
        $desk->assignedModalities()->sync([$ct->id]);

        $item = $this->orderedItem($desk,
            ['imaging_modality_id' => $ct->id],
            ['status' => 'performed']);

        // A radiologist reads across modalities — B7.3 has no desk scope.
        $this->actingAs($dictator)->post("/radiology/items/{$item->id}/report", [
            'findings' => 'Clear.', 'impression' => 'Normal.',
        ])->assertRedirect();
    }

    // ---------- room / resource booking ----------

    public function test_schedule_books_a_room_and_unschedule_frees_it(): void
    {
        $desk = $this->makeUser();
        $this->grant($desk, ['B7.2' => ['edit']]);
        $room = $this->room($desk);
        $item = $this->orderedItem($desk);

        $this->actingAs($desk)->post("/radiology/items/{$item->id}/schedule", [
            'scheduled_for' => '+2 hours', 'room_id' => $room->id,
        ])->assertRedirect();
        $item->refresh();
        $this->assertSame('scheduled', $item->status);
        $this->assertSame($room->id, $item->imaging_room_id);

        $this->actingAs($desk)->post("/radiology/items/{$item->id}/unschedule")
            ->assertRedirect();
        $this->assertNull($item->fresh()->imaging_room_id);
    }

    public function test_a_modality_bound_room_rejects_other_modalities(): void
    {
        $desk = $this->makeUser();
        $this->grant($desk, ['B7.2' => ['edit']]);
        $ct = $this->modality($desk, 'CT');
        $xray = $this->modality($desk, 'X-ray');
        $ctRoom = $this->room($desk, ['imaging_modality_id' => $ct->id]);

        $ctItem = $this->orderedItem($desk, ['imaging_modality_id' => $ct->id]);
        $xrayItem = $this->orderedItem($desk, ['imaging_modality_id' => $xray->id]);

        $this->actingAs($desk)->post("/radiology/items/{$xrayItem->id}/schedule", [
            'scheduled_for' => '+2 hours', 'room_id' => $ctRoom->id,
        ])->assertSessionHasErrors('room_id');

        $this->actingAs($desk)->post("/radiology/items/{$ctItem->id}/schedule", [
            'scheduled_for' => '+2 hours', 'room_id' => $ctRoom->id,
        ])->assertRedirect();
    }

    public function test_overlapping_room_slots_are_refused_adjacent_ones_pass(): void
    {
        $desk = $this->makeUser();
        $this->grant($desk, ['B7.2' => ['edit']]);
        $room = $this->room($desk);

        $first = $this->orderedItem($desk, ['duration_minutes' => 60]);
        $this->service()->schedule($first, now()->addHour()->toIso8601String(), $desk, $room->id);

        // Half-open overlap: inside the first study's 60-minute window.
        $clash = $this->orderedItem($desk, ['duration_minutes' => 30]);
        try {
            $this->service()->schedule($clash, now()->addMinutes(90)->toIso8601String(), $desk, $room->id);
            $this->fail('expected a room conflict');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('room_id', $e->errors());
        }

        // Exactly at the first study's end — no overlap.
        $ok = $this->orderedItem($desk, ['duration_minutes' => 30]);
        $this->service()->schedule($ok, now()->addHours(2)->toIso8601String(), $desk, $room->id);
        $this->assertSame($room->id, $ok->fresh()->imaging_room_id);

        // A different room at the same time is free.
        $other = $this->room($desk);
        $parallel = $this->orderedItem($desk, ['duration_minutes' => 60]);
        $this->service()->schedule($parallel, now()->addHour()->toIso8601String(), $desk, $other->id);
        $this->assertSame($other->id, $parallel->fresh()->imaging_room_id);
    }

    public function test_room_options_require_an_existing_room(): void
    {
        $desk = $this->makeUser();
        $this->grant($desk, ['B7.2' => ['edit']]);
        $item = $this->orderedItem($desk);

        $this->actingAs($desk)->post("/radiology/items/{$item->id}/schedule", [
            'scheduled_for' => '+2 hours', 'room_id' => 999999,
        ])->assertSessionHasErrors('room_id');
    }

    // ---------- contrast pre-checklist ----------

    public function test_a_contrast_study_refuses_perform_without_the_checklist(): void
    {
        $desk = $this->makeUser();
        $this->grant($desk, ['B7.2' => ['edit']]);
        $item = $this->orderedItem($desk, ['uses_contrast' => true]);

        $this->actingAs($desk)->post("/radiology/items/{$item->id}/perform")
            ->assertSessionHasErrors();
        $this->assertSame('ordered', $item->fresh()->status);

        // A partial checklist still gates.
        $this->actingAs($desk)->post("/radiology/items/{$item->id}/contrast-checklist", [
            'allergy_checked' => true, 'renal_function_checked' => true,
            'consent_obtained' => false,
        ])->assertRedirect();
        $this->assertFalse($item->fresh()->contrastChecklist->isComplete());
        $this->actingAs($desk)->post("/radiology/items/{$item->id}/perform")
            ->assertSessionHasErrors();
    }

    public function test_the_completed_checklist_stamps_and_unlocks_perform(): void
    {
        $desk = $this->makeUser();
        $this->grant($desk, ['B7.2' => ['edit']]);
        $item = $this->orderedItem($desk, ['uses_contrast' => true]);

        $this->actingAs($desk)->post("/radiology/items/{$item->id}/contrast-checklist", [
            'allergy_checked' => true, 'renal_function_checked' => true,
            'consent_obtained' => true, 'notes' => 'eGFR 92',
        ])->assertRedirect();

        $checklist = $item->fresh()->contrastChecklist;
        $this->assertTrue($checklist->isComplete());
        $this->assertSame($desk->id, $checklist->completed_by);
        $this->assertNotNull($checklist->completed_at);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B7.2',
            'record_type' => $checklist::class,
            'record_id' => $checklist->id,
        ]);

        $this->actingAs($desk)->post("/radiology/items/{$item->id}/perform")
            ->assertRedirect();
        $this->assertSame('performed', $item->fresh()->status);
    }

    public function test_non_contrast_studies_have_no_checklist(): void
    {
        $desk = $this->makeUser();
        $this->grant($desk, ['B7.2' => ['edit']]);
        $item = $this->orderedItem($desk, ['uses_contrast' => false]);

        $this->actingAs($desk)->post("/radiology/items/{$item->id}/contrast-checklist", [
            'allergy_checked' => true, 'renal_function_checked' => true,
            'consent_obtained' => true,
        ])->assertSessionHasErrors('item');

        // And performs freely — contrast was never required.
        $this->actingAs($desk)->post("/radiology/items/{$item->id}/perform")
            ->assertRedirect();
    }

    public function test_the_checklist_closes_once_performed(): void
    {
        $desk = $this->makeUser();
        $this->grant($desk, ['B7.2' => ['edit']]);
        $item = $this->orderedItem($desk, ['uses_contrast' => true], ['status' => 'performed']);

        $this->actingAs($desk)->post("/radiology/items/{$item->id}/contrast-checklist", [
            'allergy_checked' => true, 'renal_function_checked' => true,
            'consent_obtained' => true,
        ])->assertSessionHasErrors('item');
    }

    // ---------- PACS link ----------

    public function test_manual_pacs_link_over_http_and_its_cap(): void
    {
        $viewer = $this->makeUser();
        $this->grant($viewer, ['B7.4' => ['view']]);
        $editor = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $editor->forceFill(['company_id' => $viewer->company_id, 'branch_id' => $viewer->branch_id])->save();
        $this->grant($editor, ['B7.4' => ['view', 'edit']]);

        $item = $this->orderedItem($viewer, [], ['status' => 'performed']);

        // View-only cannot link.
        $this->actingAs($viewer)->post("/radiology/items/{$item->id}/pacs-link", [
            'study_uid' => '1.2.3.4.5',
        ])->assertForbidden();

        $this->actingAs($editor)->post("/radiology/items/{$item->id}/pacs-link", [
            'study_uid' => '1.2.840.113619.2.55.3.604688119',
            'pacs_url' => 'https://pacs.example.test/viewer?study=1.2.840',
        ])->assertRedirect();

        $item->refresh();
        $this->assertSame('1.2.840.113619.2.55.3.604688119', $item->pacs_study_uid);
        $this->assertNotNull($item->pacs_linked_at);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'B7.4',
            'record_type' => ImagingOrderItem::class,
            'record_id' => $item->id,
        ]);
    }

    public function test_the_pacs_integration_endpoint_links_and_isolates_tenants(): void
    {
        $owner = $this->makeUser();
        $item = $this->orderedItem($owner, [], ['status' => 'performed']);

        TenantContext::set($owner->company_id, $owner->branch_id);
        [, $token] = IntegrationKey::mint('pacs-node', 'pacs');
        [, $labToken] = IntegrationKey::mint('cobas-6000', 'lab_analyzer');

        // Wrong scope → 401 (the middleware rejects before the payload runs).
        $this->postJson('/api/imaging/pacs-links', [
            'imaging_order_item_id' => $item->id, 'study_uid' => '1.2.3',
        ], ['Authorization' => "Bearer {$labToken}"])->assertStatus(401);

        // Unknown item under this tenant → generic 404, never an oracle.
        $this->postJson('/api/imaging/pacs-links', [
            'imaging_order_item_id' => 999999, 'study_uid' => '1.2.3',
        ], ['Authorization' => "Bearer {$token}"])->assertStatus(404);

        $this->postJson('/api/imaging/pacs-links', [
            'imaging_order_item_id' => $item->id,
            'study_uid' => '1.2.840.113619.2.55.3.604688119',
            'url' => 'https://pacs.example.test/viewer?study=x',
        ], ['Authorization' => "Bearer {$token}"])
            ->assertStatus(201)
            ->assertJsonPath('pacs_study_uid', '1.2.840.113619.2.55.3.604688119');

        $item->refresh();
        $this->assertSame('1.2.840.113619.2.55.3.604688119', $item->pacs_study_uid);
        $this->assertSame('https://pacs.example.test/viewer?study=x', $item->pacs_url);

        // A key minted under another tenant cannot see the item.
        $other = $this->makeUser();
        TenantContext::set($other->company_id, $other->branch_id);
        [, $foreignToken] = IntegrationKey::mint('foreign-pacs', 'pacs');
        $this->postJson('/api/imaging/pacs-links', [
            'imaging_order_item_id' => $item->id, 'study_uid' => '9.9.9',
        ], ['Authorization' => "Bearer {$foreignToken}"])->assertStatus(404);
        $this->assertSame('1.2.840.113619.2.55.3.604688119', $item->fresh()->pacs_study_uid);
    }

    public function test_relinking_audits_the_old_values(): void
    {
        $editor = $this->makeUser();
        $this->grant($editor, ['B7.4' => ['edit']]);
        $item = $this->orderedItem($editor, [], [
            'status' => 'performed', 'pacs_study_uid' => 'old-uid',
            'pacs_url' => 'https://old.example.test',
        ]);

        $this->actingAs($editor)->post("/radiology/items/{$item->id}/pacs-link", [
            'study_uid' => 'new-uid', 'pacs_url' => null,
        ])->assertRedirect();

        $item->refresh();
        $this->assertSame('new-uid', $item->pacs_study_uid);
        $this->assertNull($item->pacs_url);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'B7.4',
            'record_type' => ImagingOrderItem::class,
            'record_id' => $item->id,
        ]);
    }
}
