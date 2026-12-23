<?php

namespace Tests\Feature\Visits;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Diagnosis;
use App\Models\DiagnosisCode;
use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\LabTest;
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

/** B5.7 — lab order entry: multi-test requisitions on the open
 *  encounter (D-2), per-line cancel only while `ordered` (the lab
 *  owns the line past collection), order-level cancel while pending,
 *  and the company/branch scoping the B6 worklist relies on. */
class LabOrderEntryTest extends TestCase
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

    protected function test(User $user, array $over = []): LabTest
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return LabTest::factory()->create(array_merge(['company_id' => $user->company_id], $over));
    }

    /** Post a requisition and return the fresh order. */
    protected function orderOn(Visit $visit, User $user, array $tests, array $over = []): LabOrder
    {
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/lab-orders", array_merge([
            'priority' => 'routine',
            'tests' => collect($tests)->map(fn ($id) => ['lab_test_id' => $id])->all(),
        ], $over))->assertRedirect();

        return LabOrder::latest('id')->first();
    }

    public function test_endpoints_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $visit = $this->consulting($user);
        TenantContext::set($user->company_id, $user->branch_id);
        $order = LabOrder::factory()->create([
            'encounter_id' => $visit->currentEncounter()->id, 'ordered_by' => $user->id,
        ]);
        $item = LabOrderItem::factory()->create(['lab_order_id' => $order->id]);

        $this->actingAs($user)->get('/lab-tests/search?q=fbc')->assertForbidden();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/lab-orders", [
            'priority' => 'routine', 'tests' => [['lab_test_id' => $this->test($user)->id]],
        ])->assertForbidden();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/lab-orders/items/{$item->id}/cancel")
            ->assertForbidden();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/lab-orders/{$order->id}/cancel")
            ->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B5.7']);
    }

    public function test_search_feed_scoped_active_and_matching(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.7' => ['view']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $hit = $this->test($user, ['name' => 'Full Blood Count']);
        $this->test($user, ['name' => 'Liver Function Tests']);
        $this->test($user, ['name' => 'Full Blood Retired', 'active' => false]);

        $this->actingAs($user)->get('/lab-tests/search?q=blood')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $hit->id);

        $this->actingAs($user)->get('/lab-tests/search?q=x')->assertJsonCount(0);
    }

    public function test_search_feed_hides_facility_restricted(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.7' => ['view']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $other = Branch::factory()->create(['company_id' => $user->company_id]);
        $restricted = $this->test($user, ['name' => 'Restricted panel']);
        $restricted->facilities()->sync([$other->id]);

        $this->actingAs($user)->get('/lab-tests/search?q=restricted')->assertJsonCount(0);
    }

    public function test_order_and_items_created_atomically(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.7' => ['create']]);
        $visit = $this->consulting($user);
        $t1 = $this->test($user, ['name' => 'FBC']);
        $t2 = $this->test($user, ['name' => 'Malaria RDT']);
        $dx = Diagnosis::factory()->create([
            'encounter_id' => $visit->currentEncounter()->id,
            'diagnosis_code_id' => DiagnosisCode::factory()->create(['company_id' => $user->company_id])->id,
            'entered_by' => $user->id,
        ]);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/lab-orders", [
            'priority' => 'urgent',
            'clinical_note' => 'fever + pallor',
            'tests' => [
                ['lab_test_id' => $t1->id, 'diagnosis_id' => $dx->id],
                ['lab_test_id' => $t2->id],
            ],
        ])->assertRedirect();

        $order = LabOrder::sole();
        $this->assertSame('ordered', $order->status);
        $this->assertSame('urgent', $order->priority);
        $this->assertSame('fever + pallor', $order->clinical_note);
        $this->assertSame($user->id, $order->ordered_by);          // C-9
        $this->assertNotNull($order->ordered_at);
        $this->assertSame($visit->currentEncounter()->id, $order->encounter_id);

        $items = $order->items;
        $this->assertCount(2, $items);
        $this->assertTrue($items->every(fn ($i) => $i->status === 'ordered'));
        $this->assertSame($dx->id, $items->firstWhere('lab_test_id', $t1->id)->diagnosis_id);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B5.7',
            'record_type' => LabOrder::class,
        ]);
    }

    public function test_order_requires_tests_and_rejects_duplicates(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.7' => ['create']]);
        $visit = $this->consulting($user);
        $t = $this->test($user);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/lab-orders", [
            'priority' => 'routine', 'tests' => [],
        ])->assertSessionHasErrors('tests');

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/lab-orders", [
            'priority' => 'routine',
            'tests' => [['lab_test_id' => $t->id], ['lab_test_id' => $t->id]],
        ])->assertSessionHasErrors('tests');

        $this->assertSame(0, LabOrder::count());
    }

    public function test_foreign_company_test_and_diagnosis_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.7' => ['create']]);
        $visit = $this->consulting($user);

        $foreignCompany = Company::factory()->create();
        $foreignTest = LabTest::factory()->create(['company_id' => $foreignCompany->id]);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/lab-orders", [
            'priority' => 'routine',
            'tests' => [['lab_test_id' => $foreignTest->id]],
        ])->assertSessionHasErrors('tests.0.lab_test_id');

        // A diagnosis living on a different encounter can't be the indication.
        $otherVisit = $this->consulting($user);
        $foreignDx = Diagnosis::factory()->create([
            'encounter_id' => $otherVisit->currentEncounter()->id,
            'diagnosis_code_id' => DiagnosisCode::factory()->create(['company_id' => $user->company_id])->id,
            'entered_by' => $user->id,
        ]);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/lab-orders", [
            'priority' => 'routine',
            'tests' => [['lab_test_id' => $this->test($user)->id, 'diagnosis_id' => $foreignDx->id]],
        ])->assertSessionHasErrors('tests');
    }

    public function test_item_cancel_only_while_ordered(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.7' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->test($user)->id]);
        $item = $order->items()->sole();

        // Collected belongs to the lab — the doctor's cancel refuses.
        $item->update(['status' => 'collected']);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/lab-orders/items/{$item->id}/cancel")
            ->assertSessionHasErrors('item');

        $item->update(['status' => 'ordered']);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/lab-orders/items/{$item->id}/cancel", [
            'reason' => 'duplicate — already drawn today',
        ])->assertRedirect();

        $item->refresh();
        $this->assertSame('cancelled', $item->status);
        $this->assertSame($user->id, $item->cancelled_by);
        $this->assertSame('duplicate — already drawn today', $item->cancelled_reason);

        // Second cancel on the same line is a transition violation.
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/lab-orders/items/{$item->id}/cancel")
            ->assertSessionHasErrors('item');
    }

    public function test_order_cancel_requires_all_pending(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.7' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->test($user)->id, $this->test($user)->id]);

        // One line collected → the whole-order cancel refuses.
        $order->items()->first()->update(['status' => 'collected']);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/lab-orders/{$order->id}/cancel")
            ->assertSessionHasErrors('order');
        $this->assertSame('ordered', $order->fresh()->status);

        // Back to pending → cancel stamps everything.
        $order->items()->update(['status' => 'ordered']);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/lab-orders/{$order->id}/cancel", [
            'reason' => 'patient declined',
        ])->assertRedirect();

        $order->refresh();
        $this->assertSame('cancelled', $order->status);
        $this->assertSame('patient declined', $order->cancelled_reason);
        $this->assertTrue($order->items->every(fn ($i) => $i->status === 'cancelled'));

        // Double-cancel refused.
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/lab-orders/{$order->id}/cancel")
            ->assertSessionHasErrors('order');
    }

    public function test_closed_encounter_freezes_orders(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.7' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->test($user)->id]);
        $item = $order->items()->sole();

        $visit->currentEncounter()->update(['ended_at' => now()]);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/lab-orders", [
            'priority' => 'routine', 'tests' => [['lab_test_id' => $this->test($user)->id]],
        ])->assertSessionHasErrors('tests');
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/lab-orders/items/{$item->id}/cancel")
            ->assertSessionHasErrors('item');
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/lab-orders/{$order->id}/cancel")
            ->assertSessionHasErrors('order');
    }

    public function test_order_and_item_from_another_visit_404(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.7' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $otherVisit = $this->consulting($user);

        $foreign = $this->orderOn($otherVisit, $user, [$this->test($user)->id]);
        $foreignItem = $foreign->items()->sole();

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/lab-orders/{$foreign->id}/cancel")
            ->assertNotFound();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/lab-orders/items/{$foreignItem->id}/cancel")
            ->assertNotFound();
    }

    public function test_cross_branch_order_is_invisible(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.7' => ['edit']]);
        $other = $this->makeUser(); // different branch, same TEST company
        $this->grant($other, ['B5.7' => ['create']]);

        $visit = $this->consulting($other);
        $order = $this->orderOn($visit, $other, [$this->test($other)->id]);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/lab-orders/{$order->id}/cancel")
            ->assertNotFound();
    }

    public function test_chart_payload_carries_the_orders(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.2' => ['view'], 'B5.7' => ['create', 'view']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->test($user)->id], ['priority' => 'stat']);

        $this->actingAs($user)->get("/visits/{$visit->id}/consult")
            ->assertInertia(fn ($page) => $page
                ->has('encounter.lab_orders', 1)
                ->where('encounter.lab_orders.0.status', 'ordered')
                ->where('encounter.lab_orders.0.priority', 'stat')
                ->has('encounter.lab_orders.0.items', 1)
                ->where('encounter.lab_orders.0.items.0.status', 'ordered'));
    }

    /** The composer prices each pick like the Rx drug feed — the
     *  catalogue list price (the F-3 seed) ships in the JSON. */
    public function test_search_feed_ships_the_catalogue_price(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.7' => ['view']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $this->test($user, ['name' => 'Blood film — unpriced', 'price' => null]);
        $this->test($user, ['name' => 'Full Blood Count', 'price' => 350.50]);

        // Name-ordered: the unpriced film sorts first.
        $this->actingAs($user)->get('/lab-tests/search?q=blood')
            ->assertOk()
            ->assertJsonCount(2)
            ->assertJsonPath('0.price', null)
            ->assertJsonPath('1.price', 350.5);
    }

    /** The ordered line carries the price onto the chart so the
     *  requisition reads like the priced Rx list. */
    public function test_chart_payload_carries_item_prices(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.2' => ['view'], 'B5.7' => ['create', 'view']]);
        $visit = $this->consulting($user);
        $this->orderOn($visit, $user, [$this->test($user, ['price' => 1500.75])->id]);

        $this->actingAs($user)->get("/visits/{$visit->id}/consult")
            ->assertInertia(fn ($page) => $page
                ->where('encounter.lab_orders.0.items.0.price', 1500.75));
    }
}
