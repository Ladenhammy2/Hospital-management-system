<?php

namespace Tests\Feature\Visits;

use App\Models\AdministrationRoute;
use App\Models\Allergen;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Drug;
use App\Models\Frequency;
use App\Models\Patient;
use App\Models\PatientAllergy;
use App\Models\PatientCondition;
use App\Models\Prescription;
use App\Models\PrescriptionItem;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\Visit;
use App\Services\ConsultationService;
use App\Services\VisitService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B5.6 — prescription entry: structured doses (C-3), the C-2 safety
 *  pipeline (allergy conflict / pregnancy flag / unchecked → reasoned
 *  override or hard stop at sign), duplicate blocking, prescriber
 *  record-ownership, and the draft→signed→cancelled document (D-9). */
class PrescriptionEntryTest extends TestCase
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

    /** A second prescriber on the SAME facility (record-ownership tests). */
    protected function colleague(User $user): User
    {
        $other = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $other->forceFill(['company_id' => $user->company_id, 'branch_id' => $user->branch_id])->save();

        return $other;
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

    protected function freq(User $user): Frequency
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return Frequency::factory()->create(['company_id' => $user->company_id]);
    }

    protected function route(User $user): AdministrationRoute
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return AdministrationRoute::factory()->create(['company_id' => $user->company_id]);
    }

    protected function drug(User $user, array $over = []): Drug
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return Drug::factory()->create(array_merge(['company_id' => $user->company_id], $over));
    }

    protected function itemData(User $user, array $over = []): array
    {
        return array_merge([
            'dose_amount' => 500,
            'dose_unit' => 'mg',
            'frequency_id' => $this->freq($user)->id,
            'duration_days' => 5,
            'quantity' => 15,
            'quantity_unit' => 'tab',
            'route_id' => $this->route($user)->id,
        ], $over);
    }

    /** Put a drug allergy on the visit's patient. */
    protected function allergicTo(Visit $visit, User $user, ?Allergen $allergen = null, ?string $freeText = null): void
    {
        TenantContext::set($user->company_id, $user->branch_id);
        PatientAllergy::factory()->create([
            'patient_id' => $visit->patient_id,
            'allergen_id' => $allergen?->id,
            'other_allergen' => $freeText,
            'status' => 'active',
        ]);
    }

    public function test_endpoints_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $visit = $this->consulting($user);
        TenantContext::set($user->company_id, $user->branch_id);
        $rx = Prescription::factory()->create([
            'encounter_id' => $visit->currentEncounter()->id,
            'prescriber_id' => $user->id,
        ]);

        $this->actingAs($user)->get('/drugs/search?q=amox')->assertForbidden();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/items",
            $this->itemData($user, ['other_drug' => 'x']))->assertForbidden();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/{$rx->id}/sign")
            ->assertForbidden();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/{$rx->id}/cancel")
            ->assertForbidden();
        $this->actingAs($user)->get("/prescriptions/{$rx->id}/print")->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B5.6']);
    }

    public function test_drug_search_scoped_active_and_matching(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.6' => ['view']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $penicillin = Allergen::factory()->create([
            'company_id' => $user->company_id, 'category' => 'drug', 'name' => 'Penicillin',
        ]);
        $hit = $this->drug($user, ['name' => 'Amoxicillin 500mg', 'strength' => '500mg']);
        $hit->allergens()->sync([$penicillin->id]);
        $this->drug($user, ['name' => 'Paracetamol 500mg']);
        $this->drug($user, ['name' => 'Amoxiclav retired', 'active' => false]);

        $this->actingAs($user)->get('/drugs/search?q=amox')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $hit->id)
            ->assertJsonPath('0.allergens.0', 'Penicillin');

        $this->actingAs($user)->get('/drugs/search?q=x')->assertJsonCount(0); // < 2 chars
    }

    public function test_drug_search_hides_facility_restricted(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.6' => ['view']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $other = Branch::factory()->create(['company_id' => $user->company_id]);
        $restricted = $this->drug($user, ['name' => 'Restricted drug']);
        $restricted->facilities()->sync([$other->id]);

        $this->actingAs($user)->get('/drugs/search?q=restricted')->assertJsonCount(0);
    }

    public function test_add_item_creates_draft_with_structured_line(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.6' => ['create']]);
        $visit = $this->consulting($user);
        $drug = $this->drug($user, ['name' => 'Amoxicillin 500mg capsule']);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/items",
            $this->itemData($user, ['drug_id' => $drug->id, 'sig' => 'after food']))
            ->assertRedirect();

        $rx = Prescription::sole();
        $this->assertSame('draft', $rx->status);
        $this->assertSame($visit->currentEncounter()->id, $rx->encounter_id);
        $this->assertSame($user->id, $rx->prescriber_id);

        $item = $rx->items()->sole();
        $this->assertSame($drug->id, $item->drug_id);
        $this->assertEquals('500.00', (string) $item->dose_amount);
        $this->assertSame('mg', $item->dose_unit);
        $this->assertSame('after food', $item->sig);
        $this->assertFalse($item->allergy_conflict);
        $this->assertFalse($item->unchecked);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B5.6',
            'record_type' => PrescriptionItem::class,
        ]);
    }

    public function test_structured_dose_fields_are_mandatory(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.6' => ['create']]);
        $visit = $this->consulting($user);

        // C-3 — no free-text doses: every structured field is required.
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/items", [
            'other_drug' => 'some syrup',
        ])->assertSessionHasErrors(['dose_amount', 'dose_unit', 'frequency_id', 'duration_days', 'quantity', 'quantity_unit', 'route_id']);

        // A drug or free-text name is required.
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/items",
            $this->itemData($user))->assertSessionHasErrors(['drug_id', 'other_drug']);

        $this->assertSame(0, PrescriptionItem::count());
    }

    public function test_foreign_company_drug_and_vocab_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.6' => ['create']]);
        $visit = $this->consulting($user);

        $foreignCompany = Company::factory()->create();
        $foreign = Drug::factory()->create(['company_id' => $foreignCompany->id]);
        $foreignFreq = Frequency::factory()->create(['company_id' => $foreignCompany->id]);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/items",
            $this->itemData($user, ['drug_id' => $foreign->id]))
            ->assertSessionHasErrors('drug_id');

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/items",
            $this->itemData($user, ['other_drug' => 'x', 'frequency_id' => $foreignFreq->id]))
            ->assertSessionHasErrors('frequency_id');
    }

    public function test_free_text_drug_is_stamped_unchecked(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.6' => ['create', 'edit']]);
        $visit = $this->consulting($user);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/items",
            $this->itemData($user, ['other_drug' => 'Herbal tonic from home']))
            ->assertRedirect();

        $item = PrescriptionItem::sole();
        $this->assertNull($item->drug_id);
        $this->assertSame('Herbal tonic from home', $item->other_drug);
        $this->assertTrue($item->unchecked); // no formulary check possible
    }

    public function test_allergy_conflict_blocks_sign_until_reasoned_override(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.6' => ['create', 'edit']]);
        $visit = $this->consulting($user);

        $penicillin = Allergen::factory()->create([
            'company_id' => $user->company_id, 'category' => 'drug', 'name' => 'Penicillin',
        ]);
        $this->allergicTo($visit, $user, allergen: $penicillin);
        $amox = $this->drug($user, ['name' => 'Amoxicillin 500mg capsule']);
        $amox->allergens()->sync([$penicillin->id]);

        // The flag is stamped at add time — the C-2 heads-up.
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/items",
            $this->itemData($user, ['drug_id' => $amox->id]))->assertRedirect();
        $rx = Prescription::sole();
        $this->assertTrue($rx->items()->sole()->allergy_conflict);

        // Hard stop — signing without a reason refuses.
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/{$rx->id}/sign")
            ->assertSessionHasErrors('sign');
        $this->assertSame('draft', $rx->fresh()->status);

        // The reasoned override signs — stamped on the item and echoed in audit.
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/{$rx->id}/sign", [
            'overrides' => [$rx->items()->sole()->id => 'test dose tolerated previously; will monitor'],
        ])->assertRedirect();

        $rx->refresh();
        $this->assertSame('signed', $rx->status);
        $this->assertSame($user->id, $rx->signed_by);
        $this->assertNotNull($rx->signed_at);
        $this->assertSame('test dose tolerated previously; will monitor',
            $rx->items()->sole()->override_reason);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'B5.6',
            'record_type' => Prescription::class,
        ]);
    }

    public function test_free_text_allergy_name_matches_drug(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.6' => ['create']]);
        $visit = $this->consulting($user);

        // The allergy was typed free-text — no allergen link, name match.
        $this->allergicTo($visit, $user, freeText: 'Amoxicillin');
        $drug = $this->drug($user, ['name' => 'Amoxicillin 250mg/5ml suspension']);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/items",
            $this->itemData($user, ['drug_id' => $drug->id]))->assertRedirect();

        $this->assertTrue(PrescriptionItem::sole()->allergy_conflict);
    }

    public function test_pregnancy_flag_on_pregnant_patient(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.6' => ['create', 'edit']]);
        $visit = $this->consulting($user);

        TenantContext::set($user->company_id, $user->branch_id);
        PatientCondition::factory()->create([
            'patient_id' => $visit->patient_id,
            'name' => 'Pregnancy (2nd trimester)',
            'status' => 'active',
        ]);
        $drug = $this->drug($user, ['pregnancy_caution' => true]);
        $safe = $this->drug($user, ['pregnancy_caution' => false]);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/items",
            $this->itemData($user, ['drug_id' => $drug->id]))->assertRedirect();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/items",
            $this->itemData($user, ['drug_id' => $safe->id]))->assertRedirect();

        $rx = Prescription::sole();
        $this->assertTrue($rx->items()->where('drug_id', $drug->id)->sole()->pregnancy_flag);
        $this->assertFalse($rx->items()->where('drug_id', $safe->id)->sole()->pregnancy_flag);
    }

    public function test_duplicate_drug_blocked_on_same_document(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.6' => ['create']]);
        $visit = $this->consulting($user);
        $drug = $this->drug($user);

        $data = $this->itemData($user, ['drug_id' => $drug->id]);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/items", $data);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/items", $data)
            ->assertSessionHasErrors('drug');

        $this->assertSame(1, PrescriptionItem::count());
    }

    public function test_remove_item_soft_deletes_and_only_in_draft(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.6' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $drug = $this->drug($user);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/items",
            $this->itemData($user, ['drug_id' => $drug->id]));
        $rx = Prescription::sole();
        $item = $rx->items()->sole();

        $this->actingAs($user)->delete("/visits/{$visit->id}/consult/prescriptions/items/{$item->id}")
            ->assertRedirect();
        $this->assertSoftDeleted($item);

        // After signing the frozen line can't be pulled.
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/items",
            $this->itemData($user, ['drug_id' => $this->drug($user)->id]));
        $rx->refresh();
        $live = $rx->items()->sole();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/{$rx->id}/sign");
        $this->actingAs($user)->delete("/visits/{$visit->id}/consult/prescriptions/items/{$live->id}")
            ->assertSessionHasErrors('sign');
    }

    public function test_only_the_prescriber_signs_their_draft(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.6' => ['create', 'edit']]);
        $other = $this->colleague($user);
        $this->grant($other, ['B5.6' => ['create', 'edit']]);
        $visit = $this->consulting($user);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/items",
            $this->itemData($user, ['drug_id' => $this->drug($user)->id]));
        $rx = Prescription::sole();

        // A colleague with the same capability still can't sign — record ownership.
        $this->actingAs($other)->post("/visits/{$visit->id}/consult/prescriptions/{$rx->id}/sign")
            ->assertSessionHasErrors('sign');
        $this->assertSame('draft', $rx->fresh()->status);

        // Their own draft is separate — firstOrCreate per prescriber.
        $this->actingAs($other)->post("/visits/{$visit->id}/consult/prescriptions/items",
            $this->itemData($other, ['drug_id' => $this->drug($other)->id]));
        $this->assertSame(2, Prescription::count());
        $this->assertSame($other->id, Prescription::where('prescriber_id', $other->id)->sole()->prescriber_id);
    }

    public function test_empty_and_non_draft_sign_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.6' => ['create', 'edit']]);
        $visit = $this->consulting($user);

        // Nothing to sign.
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/items",
            $this->itemData($user, ['drug_id' => $this->drug($user)->id]));
        $rx = Prescription::sole();
        $rx->items()->delete(); // soft-delete the only line
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/{$rx->id}/sign")
            ->assertSessionHasErrors('sign');

        // Re-signing a signed document is a transition violation.
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/items",
            $this->itemData($user, ['drug_id' => $this->drug($user)->id]));
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/{$rx->id}/sign")
            ->assertRedirect();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/{$rx->id}/sign")
            ->assertSessionHasErrors('sign');
    }

    public function test_closed_encounter_freezes_the_document(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.6' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/items",
            $this->itemData($user, ['drug_id' => $this->drug($user)->id]));
        $rx = Prescription::sole();
        $item = $rx->items()->sole();

        $visit->currentEncounter()->update(['ended_at' => now()]);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/items",
            $this->itemData($user, ['other_drug' => 'too late']))
            ->assertSessionHasErrors('drug');
        $this->actingAs($user)->delete("/visits/{$visit->id}/consult/prescriptions/items/{$item->id}")
            ->assertSessionHasErrors('item');
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/{$rx->id}/sign")
            ->assertSessionHasErrors('sign');
    }

    public function test_signed_rx_cancels_with_reason_and_only_once(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.6' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/items",
            $this->itemData($user, ['drug_id' => $this->drug($user)->id]));
        $rx = Prescription::sole();

        // A draft can't be cancelled — wrong transition.
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/{$rx->id}/cancel")
            ->assertSessionHasErrors('cancel');

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/{$rx->id}/sign");
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/{$rx->id}/cancel", [
            'reason' => 'patient left before collection',
        ])->assertRedirect();

        $rx->refresh();
        $this->assertSame('cancelled', $rx->status);
        $this->assertSame($user->id, $rx->cancelled_by);
        $this->assertSame('patient left before collection', $rx->cancelled_reason);

        // Twice is refused — the transition map is one-way.
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/{$rx->id}/cancel")
            ->assertSessionHasErrors('cancel');

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'B5.6',
            'record_type' => Prescription::class,
        ]);
    }

    public function test_prescription_and_item_from_another_visit_404(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.6' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $otherVisit = $this->consulting($user);

        $this->actingAs($user)->post("/visits/{$otherVisit->id}/consult/prescriptions/items",
            $this->itemData($user, ['drug_id' => $this->drug($user)->id]));
        $foreign = Prescription::sole();
        $foreignItem = $foreign->items()->sole();

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/{$foreign->id}/sign")
            ->assertNotFound();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/{$foreign->id}/cancel")
            ->assertNotFound();
        $this->actingAs($user)->delete("/visits/{$visit->id}/consult/prescriptions/items/{$foreignItem->id}")
            ->assertNotFound();
    }

    public function test_cross_branch_prescription_is_invisible(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.6' => ['edit', 'view']]);
        $other = $this->makeUser(); // different branch, same TEST company
        $this->grant($other, ['B5.6' => ['create']]);

        $visit = $this->consulting($other);
        $this->actingAs($other)->post("/visits/{$visit->id}/consult/prescriptions/items",
            $this->itemData($other, ['drug_id' => $this->drug($other)->id]));
        $rx = Prescription::sole();

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/{$rx->id}/sign")
            ->assertNotFound();
        $this->actingAs($user)->get("/prescriptions/{$rx->id}/print")->assertNotFound();
    }

    public function test_chart_payload_carries_the_prescription(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.2' => ['view'], 'B5.6' => ['create', 'edit', 'view']]);
        $visit = $this->consulting($user);
        $drug = $this->drug($user, ['name' => 'Amoxicillin 500mg capsule']);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/items",
            $this->itemData($user, ['drug_id' => $drug->id]));

        $this->actingAs($user)->get("/visits/{$visit->id}/consult")
            ->assertInertia(fn ($page) => $page
                ->has('encounter.prescriptions', 1)
                ->where('encounter.prescriptions.0.status', 'draft')
                ->has('encounter.prescriptions.0.items', 1)
                ->has('prescriptionVocab.frequencies', 1)
                ->has('prescriptionVocab.routes', 1));
    }

    public function test_print_page_renders_for_signed_rx(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.6' => ['create', 'edit', 'view']]);
        $visit = $this->consulting($user);
        $drug = $this->drug($user, ['name' => 'Paracetamol 500mg']);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/items",
            $this->itemData($user, ['drug_id' => $drug->id]));
        $rx = Prescription::sole();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/{$rx->id}/sign");

        $this->actingAs($user)->get("/prescriptions/{$rx->id}/print")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Prescriptions/Print')
                ->where('rx.status', 'signed')
                ->where('rx.signed_by', $user->name)
                ->has('items', 1));

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'view', 'page_key' => 'B5.6',
            'record_type' => Prescription::class,
        ]);
    }
}
