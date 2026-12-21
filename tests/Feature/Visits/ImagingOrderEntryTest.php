<?php

namespace Tests\Feature\Visits;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Diagnosis;
use App\Models\DiagnosisCode;
use App\Models\ImagingModality;
use App\Models\ImagingOrder;
use App\Models\ImagingOrderItem;
use App\Models\ImagingTest;
use App\Models\Patient;
use App\Models\PatientAllergy;
use App\Models\PatientCondition;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\Visit;
use App\Services\ConsultationService;
use App\Services\VisitService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B5.8 — imaging order entry: multi-study requisitions on the open
 *  encounter (D-2), per-line cancel only while `ordered` (radiology
 *  owns the line past scheduling), order-level cancel while pending,
 *  the safety stamps (contrast allergy / pregnancy vs ionizing), and
 *  the company/branch scoping the B7.1 worklist relies on. */
class ImagingOrderEntryTest extends TestCase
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

    protected function study(User $user, array $over = []): ImagingTest
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return ImagingTest::factory()->create(array_merge(['company_id' => $user->company_id], $over));
    }

    protected function orderOn(Visit $visit, User $user, array $tests, array $over = []): ImagingOrder
    {
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/imaging-orders", array_merge([
            'priority' => 'routine',
            'tests' => collect($tests)->map(fn ($id) => is_array($id) ? $id : ['imaging_test_id' => $id])->all(),
        ], $over))->assertRedirect();

        return ImagingOrder::latest('id')->first();
    }

    public function test_endpoints_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $visit = $this->consulting($user);
        TenantContext::set($user->company_id, $user->branch_id);
        $order = ImagingOrder::factory()->create([
            'encounter_id' => $visit->currentEncounter()->id, 'ordered_by' => $user->id,
        ]);
        $item = ImagingOrderItem::factory()->create(['imaging_order_id' => $order->id]);

        $this->actingAs($user)->get('/imaging-tests/search?q=cxr')->assertForbidden();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/imaging-orders", [
            'priority' => 'routine', 'tests' => [['imaging_test_id' => $this->study($user)->id]],
        ])->assertForbidden();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/imaging-orders/items/{$item->id}/cancel")
            ->assertForbidden();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/imaging-orders/{$order->id}/cancel")
            ->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B5.8']);
    }

    public function test_search_feed_scoped_active_and_matching(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.8' => ['view']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $hit = $this->study($user, ['name' => 'Chest X-ray PA']);
        $this->study($user, ['name' => 'Abdominal Ultrasound']);
        $this->study($user, ['name' => 'Chest X-ray Retired', 'active' => false]);

        $this->actingAs($user)->get('/imaging-tests/search?q=chest')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $hit->id);

        $this->actingAs($user)->get('/imaging-tests/search?q=x')->assertJsonCount(0);
    }

    public function test_search_feed_hides_facility_restricted(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.8' => ['view']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $other = Branch::factory()->create(['company_id' => $user->company_id]);
        $restricted = $this->study($user, ['name' => 'Restricted scanner']);
        $restricted->facilities()->sync([$other->id]);

        $this->actingAs($user)->get('/imaging-tests/search?q=restricted')->assertJsonCount(0);
    }

    public function test_order_and_items_created_atomically_with_side(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.8' => ['create']]);
        $visit = $this->consulting($user);
        $t1 = $this->study($user, ['name' => 'Chest X-ray PA']);
        $t2 = $this->study($user, ['name' => 'Knee X-ray']);
        $dx = Diagnosis::factory()->create([
            'encounter_id' => $visit->currentEncounter()->id,
            'diagnosis_code_id' => DiagnosisCode::factory()->create(['company_id' => $user->company_id])->id,
            'entered_by' => $user->id,
        ]);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/imaging-orders", [
            'priority' => 'urgent',
            'clinical_note' => 'trauma — rule out fracture',
            'tests' => [
                ['imaging_test_id' => $t1->id, 'diagnosis_id' => $dx->id],
                ['imaging_test_id' => $t2->id, 'side' => 'left'],
            ],
        ])->assertRedirect();

        $order = ImagingOrder::sole();
        $this->assertSame('ordered', $order->status);
        $this->assertSame('urgent', $order->priority);
        $this->assertSame('trauma — rule out fracture', $order->clinical_note);
        $this->assertSame($user->id, $order->ordered_by);          // C-9
        $this->assertNotNull($order->ordered_at);
        $this->assertSame($visit->currentEncounter()->id, $order->encounter_id);

        $items = $order->items;
        $this->assertCount(2, $items);
        $this->assertTrue($items->every(fn ($i) => $i->status === 'ordered'));
        $this->assertSame($dx->id, $items->firstWhere('imaging_test_id', $t1->id)->diagnosis_id);
        $this->assertSame('left', $items->firstWhere('imaging_test_id', $t2->id)->side);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B5.8',
            'record_type' => ImagingOrder::class,
        ]);
    }

    public function test_order_requires_studies_and_rejects_duplicates(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.8' => ['create']]);
        $visit = $this->consulting($user);
        $t = $this->study($user);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/imaging-orders", [
            'priority' => 'routine', 'tests' => [],
        ])->assertSessionHasErrors('tests');

        // Same study + same side twice is a slip…
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/imaging-orders", [
            'priority' => 'routine',
            'tests' => [
                ['imaging_test_id' => $t->id, 'side' => 'left'],
                ['imaging_test_id' => $t->id, 'side' => 'left'],
            ],
        ])->assertSessionHasErrors('tests');

        // …but left and right of the same study are two real lines.
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/imaging-orders", [
            'priority' => 'routine',
            'tests' => [
                ['imaging_test_id' => $t->id, 'side' => 'left'],
                ['imaging_test_id' => $t->id, 'side' => 'right'],
            ],
        ])->assertRedirect();
        $this->assertSame(2, ImagingOrder::sole()->items()->count());
    }

    public function test_invalid_side_and_foreign_test_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.8' => ['create']]);
        $visit = $this->consulting($user);
        $t = $this->study($user);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/imaging-orders", [
            'priority' => 'routine',
            'tests' => [['imaging_test_id' => $t->id, 'side' => 'sideways']],
        ])->assertSessionHasErrors('tests.0.side');

        $foreignCompany = Company::factory()->create();
        $foreignTest = ImagingTest::factory()->create(['company_id' => $foreignCompany->id]);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/imaging-orders", [
            'priority' => 'routine',
            'tests' => [['imaging_test_id' => $foreignTest->id]],
        ])->assertSessionHasErrors('tests.0.imaging_test_id');

        // A diagnosis living on a different encounter can't be the indication.
        $otherVisit = $this->consulting($user);
        $foreignDx = Diagnosis::factory()->create([
            'encounter_id' => $otherVisit->currentEncounter()->id,
            'diagnosis_code_id' => DiagnosisCode::factory()->create(['company_id' => $user->company_id])->id,
            'entered_by' => $user->id,
        ]);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/imaging-orders", [
            'priority' => 'routine',
            'tests' => [['imaging_test_id' => $t->id, 'diagnosis_id' => $foreignDx->id]],
        ])->assertSessionHasErrors('tests');
    }

    public function test_contrast_allergy_stamps_the_flag(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.8' => ['create']]);
        $visit = $this->consulting($user);
        $patient = $visit->patient;

        // Free-text contrast allergy on the patient's list.
        TenantContext::set($user->company_id, $user->branch_id);
        PatientAllergy::create([
            'patient_id' => $patient->id,
            'other_allergen' => 'Iodinated contrast media',
            'status' => 'active',
            'recorded_by' => $user->id,
        ]);

        $contrast = $this->study($user, ['name' => 'CT Abdomen with Contrast', 'uses_contrast' => true]);
        $plain = $this->study($user, ['name' => 'Chest X-ray PA', 'uses_contrast' => false]);

        $order = $this->orderOn($visit, $user, [$contrast->id, $plain->id]);

        $flagged = $order->items->firstWhere('imaging_test_id', $contrast->id);
        $clean = $order->items->firstWhere('imaging_test_id', $plain->id);
        $this->assertTrue($flagged->contrast_flag);
        $this->assertFalse($clean->contrast_flag);
    }

    public function test_pregnancy_flags_ionizing_studies_only(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.8' => ['create']]);
        $visit = $this->consulting($user);
        $patient = $visit->patient;

        TenantContext::set($user->company_id, $user->branch_id);
        PatientCondition::create([
            'patient_id' => $patient->id,
            'name' => 'Pregnancy (1st trimester)',
            'code' => 'Z33.1',
            'status' => 'active',
            'recorded_by' => $user->id,
        ]);

        $xray = ImagingModality::factory()->create(['company_id' => $user->company_id, 'ionizing' => true]);
        $us = ImagingModality::factory()->create(['company_id' => $user->company_id, 'ionizing' => false]);
        $xr = $this->study($user, ['name' => 'Chest X-ray', 'imaging_modality_id' => $xray->id]);
        $sono = $this->study($user, ['name' => 'Abdominal US', 'imaging_modality_id' => $us->id]);

        $order = $this->orderOn($visit, $user, [$xr->id, $sono->id]);

        $this->assertTrue($order->items->firstWhere('imaging_test_id', $xr->id)->pregnancy_flag);
        $this->assertFalse($order->items->firstWhere('imaging_test_id', $sono->id)->pregnancy_flag);
    }

    public function test_item_cancel_only_while_ordered(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.8' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->study($user)->id]);
        $item = $order->items()->sole();

        // Scheduled belongs to radiology — the doctor's cancel refuses.
        $item->update(['status' => 'scheduled']);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/imaging-orders/items/{$item->id}/cancel")
            ->assertSessionHasErrors('item');

        $item->update(['status' => 'ordered']);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/imaging-orders/items/{$item->id}/cancel", [
            'reason' => 'duplicate — rebooked under a different modality',
        ])->assertRedirect();

        $item->refresh();
        $this->assertSame('cancelled', $item->status);
        $this->assertSame($user->id, $item->cancelled_by);
        $this->assertSame('duplicate — rebooked under a different modality', $item->cancelled_reason);

        // Second cancel on the same line is a transition violation.
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/imaging-orders/items/{$item->id}/cancel")
            ->assertSessionHasErrors('item');
    }

    public function test_order_cancel_requires_all_pending(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.8' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->study($user)->id, $this->study($user)->id]);

        // One study scheduled → the whole-order cancel refuses.
        $order->items()->first()->update(['status' => 'scheduled']);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/imaging-orders/{$order->id}/cancel")
            ->assertSessionHasErrors('order');
        $this->assertSame('ordered', $order->fresh()->status);

        // Back to pending → cancel stamps everything.
        $order->items()->update(['status' => 'ordered']);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/imaging-orders/{$order->id}/cancel", [
            'reason' => 'patient declined',
        ])->assertRedirect();

        $order->refresh();
        $this->assertSame('cancelled', $order->status);
        $this->assertSame('patient declined', $order->cancelled_reason);
        $this->assertTrue($order->items->every(fn ($i) => $i->status === 'cancelled'));

        // Double-cancel refused.
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/imaging-orders/{$order->id}/cancel")
            ->assertSessionHasErrors('order');
    }

    public function test_closed_encounter_freezes_orders(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.8' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->study($user)->id]);
        $item = $order->items()->sole();

        $visit->currentEncounter()->update(['ended_at' => now()]);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/imaging-orders", [
            'priority' => 'routine', 'tests' => [['imaging_test_id' => $this->study($user)->id]],
        ])->assertSessionHasErrors('tests');
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/imaging-orders/items/{$item->id}/cancel")
            ->assertSessionHasErrors('item');
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/imaging-orders/{$order->id}/cancel")
            ->assertSessionHasErrors('order');
    }

    public function test_order_and_item_from_another_visit_404(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.8' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $otherVisit = $this->consulting($user);

        $foreign = $this->orderOn($otherVisit, $user, [$this->study($user)->id]);
        $foreignItem = $foreign->items()->sole();

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/imaging-orders/{$foreign->id}/cancel")
            ->assertNotFound();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/imaging-orders/items/{$foreignItem->id}/cancel")
            ->assertNotFound();
    }

    public function test_cross_branch_order_is_invisible(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.8' => ['edit']]);
        $other = $this->makeUser(); // different branch, same TEST company
        $this->grant($other, ['B5.8' => ['create']]);

        $visit = $this->consulting($other);
        $order = $this->orderOn($visit, $other, [$this->study($other)->id]);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/imaging-orders/{$order->id}/cancel")
            ->assertNotFound();
    }

    public function test_chart_payload_carries_the_orders(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.2' => ['view'], 'B5.8' => ['create', 'view']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [['imaging_test_id' => $this->study($user)->id, 'side' => 'right']],
            ['priority' => 'stat']);

        $this->actingAs($user)->get("/visits/{$visit->id}/consult")
            ->assertInertia(fn ($page) => $page
                ->has('encounter.imaging_orders', 1)
                ->where('encounter.imaging_orders.0.status', 'ordered')
                ->where('encounter.imaging_orders.0.priority', 'stat')
                ->has('encounter.imaging_orders.0.items', 1)
                ->where('encounter.imaging_orders.0.items.0.status', 'ordered')
                ->where('encounter.imaging_orders.0.items.0.side', 'right'));
    }

    public function test_search_feed_ships_the_catalogue_price(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.8' => ['view']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $this->study($user, ['name' => 'Chest X-ray AP — unpriced', 'price' => null]);
        $this->study($user, ['name' => 'Chest X-ray PA', 'price' => 1200.50]);

        // Name-ordered: the AP view sorts first.
        $this->actingAs($user)->get('/imaging-tests/search?q=chest')
            ->assertOk()
            ->assertJsonCount(2)
            ->assertJsonPath('0.price', null)
            ->assertJsonPath('1.price', 1200.5);
    }

    /** The ordered line carries the price onto the chart so the
     *  imaging requisition reads like the lab/Rx sections. */
    public function test_chart_payload_carries_item_prices(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.2' => ['view'], 'B5.8' => ['create', 'view']]);
        $visit = $this->consulting($user);
        $this->orderOn($visit, $user, [$this->study($user, ['price' => 2500.75])->id]);

        $this->actingAs($user)->get("/visits/{$visit->id}/consult")
            ->assertInertia(fn ($page) => $page
                ->where('encounter.imaging_orders.0.items.0.price', 2500.75));
    }

    /** The approved report's attachments read back on the chart —
     *  only for viewers holding B7.4 view (the image itself still
     *  streams through the scoped route). */
    public function test_chart_report_ships_images_for_b74_viewers_only(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.2' => ['view'], 'B5.8' => ['create', 'view'], 'B7.4' => ['view']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->study($user)->id]);
        $item = $order->items->sole();

        TenantContext::set($user->company_id, $user->branch_id);
        $report = \App\Models\ImagingReport::factory()->create([
            'imaging_order_item_id' => $item->id,
            'status' => 'approved',
            'approved_at' => now(),
            'approved_by' => $user->id,
            // The factory defaults mint their own tenant — scope the
            // report + image to this facility or the tenant scope
            // hides them.
            'company_id' => $user->company_id,
            'branch_id' => $user->branch_id,
        ]);
        \App\Models\ImagingReportImage::factory()->create([
            'imaging_report_id' => $report->id,
            'original_name' => 'cxr-ap.png',
            'company_id' => $user->company_id,
            'branch_id' => $user->branch_id,
        ]);

        $this->actingAs($user)->get("/visits/{$visit->id}/consult")
            ->assertInertia(fn ($page) => $page
                ->where('encounter.imaging_orders.0.items.0.report.images.0.name', 'cxr-ap.png'));

        // A chart viewer without B7.4 gets an empty list — no leak.
        $plain = $this->makeUser();
        $plain->forceFill(['branch_id' => $user->branch_id])->save(); // same facility, in scope
        $this->grant($plain, ['B5.2' => ['view'], 'B5.8' => ['view']]);
        $this->actingAs($plain)->get("/visits/{$visit->id}/consult")
            ->assertInertia(fn ($page) => $page
                ->has('encounter.imaging_orders.0.items.0.report.images', 0));
    }
}
