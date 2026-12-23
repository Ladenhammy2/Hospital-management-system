<?php

namespace Tests\Feature\Laboratory;

use App\Models\Branch;
use App\Models\CollectionMethod;
use App\Models\Company;
use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\LabSample;
use App\Models\LabTest;
use App\Models\Patient;
use App\Models\RejectionReason;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\SpecimenContainer;
use App\Models\SpecimenType;
use App\Models\User;
use App\Models\Visit;
use App\Services\ConsultationService;
use App\Services\VisitService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B6.1–B6.4 — the specimen lifecycle: worklist feed → collect (LAB-
 *  accession minted in-transaction, one tube per specimen type) →
 *  receive (accession scan or row action) → reject (A6.16 reason
 *  mandatory, items roll back to `ordered`). Tenant re-verify on every
 *  endpoint, denied attempts audited. */
class LabSampleLifecycleTest extends TestCase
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

    /** An ordered requisition on the visit's open encounter. */
    protected function orderOn(Visit $visit, User $user, array $testIds, array $over = []): LabOrder
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $order = LabOrder::factory()->create(array_merge([
            'encounter_id' => $visit->currentEncounter()->id,
            'ordered_by' => $user->id,
            'company_id' => $user->company_id,
            'branch_id' => $user->branch_id,
        ], $over));

        foreach ($testIds as $id) {
            LabOrderItem::factory()->create([
                'lab_order_id' => $order->id,
                'lab_test_id' => $id,
                'company_id' => $user->company_id,
                'branch_id' => $user->branch_id,
            ]);
        }

        return $order->fresh('items');
    }

    protected function collect(LabOrder $order, User $user, array $extra = []): LabSample
    {
        $this->actingAs($user)->post("/laboratory/orders/{$order->id}/collect", array_merge([
            'item_ids' => $order->items->pluck('id')->all(),
        ], $extra))->assertRedirect();

        return LabSample::latest('id')->first();
    }

    public function test_guests_redirect_to_login(): void
    {
        $this->get('/laboratory')->assertRedirect('/login');
        $this->post('/laboratory/orders/1/collect', [])->assertRedirect('/login');
        $this->post('/laboratory/samples/1/receive', [])->assertRedirect('/login');
    }

    public function test_endpoints_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->test($user)->id]);

        // A real tube so the bindings resolve and the permission gate
        // — not a 404 — is what refuses the call.
        TenantContext::set($user->company_id, $user->branch_id);
        $sample = LabSample::factory()->create([
            'lab_order_id' => $order->id,
            'company_id' => $user->company_id,
            'branch_id' => $user->branch_id,
            'collected_by' => $user->id,
        ]);

        $this->actingAs($user)->get('/laboratory')->assertForbidden();
        $this->actingAs($user)->post("/laboratory/orders/{$order->id}/collect", [
            'item_ids' => [$order->items->first()->id],
        ])->assertForbidden();
        $this->actingAs($user)->post('/laboratory/samples/receive', [
            'accession_number' => $sample->accession_number,
        ])->assertForbidden();
        $this->actingAs($user)->post("/laboratory/samples/{$sample->id}/receive")->assertForbidden();
        $this->actingAs($user)->post("/laboratory/samples/{$sample->id}/reject", [])->assertForbidden();
        $this->actingAs($user)->get("/laboratory/samples/{$sample->id}/label")->assertForbidden();

        foreach (['B6.1', 'B6.2', 'B6.3', 'B6.4'] as $key) {
            $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => $key]);
        }
    }

    public function test_worklist_feed_groups_orders_and_shows_bench(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.1' => ['view'], 'B6.2' => ['edit', 'view']]);
        $visit = $this->consulting($user);

        $specA = SpecimenType::factory()->create(['company_id' => $user->company_id]);
        $specB = SpecimenType::factory()->create(['company_id' => $user->company_id]);
        $t1 = $this->test($user, ['specimen_type_id' => $specA->id]);
        $t2 = $this->test($user, ['specimen_type_id' => $specA->id]);
        $t3 = $this->test($user, ['specimen_type_id' => $specB->id]);

        $order = $this->orderOn($visit, $user, [$t1->id, $t2->id, $t3->id], ['priority' => 'stat']);
        $sample = $this->collect($this->orderOn($visit, $user, [$this->test($user)->id]), $user);

        $this->actingAs($user)->get('/laboratory')
            ->assertInertia(fn ($page) => $page
                ->component('Laboratory/Worklist')
                ->has('orders', 1)
                ->where('orders.0.priority', 'stat')
                ->has('orders.0.specimen_groups', 2)
                ->has('orders.0.specimen_groups.0.items', 2)
                ->has('bench', 1)
                ->where('bench.0.accession_number', $sample->accession_number)
                ->where('bench.0.status', 'collected')
                ->where('stats.to_collect', 3)
                ->where('stats.drawn', 1));

        $this->assertDatabaseHas('audit_entries', ['action' => 'view', 'page_key' => 'B6.1']);
    }

    public function test_collect_mints_accession_flips_items_and_audits(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.2' => ['edit']]);
        $visit = $this->consulting($user);

        $spec = SpecimenType::factory()->create(['company_id' => $user->company_id]);
        $container = SpecimenContainer::factory()->create(['company_id' => $user->company_id]);
        $method = CollectionMethod::factory()->create(['company_id' => $user->company_id]);
        $t = $this->test($user, ['specimen_type_id' => $spec->id, 'default_container_id' => $container->id]);

        $order = $this->orderOn($visit, $user, [$t->id]);
        $item = $order->items->sole();
        $sample = $this->collect($order, $user, ['collection_method_id' => $method->id]);

        $this->assertMatchesRegularExpression('/^LAB-\d{6}$/', $sample->accession_number);
        $this->assertSame('collected', $sample->status);
        $this->assertSame($spec->id, $sample->specimen_type_id);
        $this->assertSame($container->id, $sample->container_id); // test default backfill
        $this->assertSame($method->id, $sample->collection_method_id);
        $this->assertSame($user->id, $sample->collected_by);
        $this->assertSame($user->company_id, $sample->company_id);
        $this->assertSame($user->branch_id, $sample->branch_id);
        $this->assertSame('collected', $item->fresh()->status);
        $this->assertTrue($sample->items->contains($item->id));

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B6.2', 'record_type' => LabSample::class,
        ]);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'B6.2', 'record_type' => LabOrderItem::class,
        ]);
    }

    public function test_collect_groups_one_tube_per_specimen_type(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.2' => ['edit']]);
        $visit = $this->consulting($user);

        $specA = SpecimenType::factory()->create(['company_id' => $user->company_id]);
        $specB = SpecimenType::factory()->create(['company_id' => $user->company_id]);
        $t1 = $this->test($user, ['specimen_type_id' => $specA->id]);
        $t2 = $this->test($user, ['specimen_type_id' => $specB->id]);

        $order = $this->orderOn($visit, $user, [$t1->id, $t2->id]);

        $this->actingAs($user)->post("/laboratory/orders/{$order->id}/collect", [
            'item_ids' => $order->items->pluck('id')->all(),
        ])->assertSessionHasErrors('collect');

        $this->assertSame(0, LabSample::count());
    }

    public function test_collect_refuses_already_moving_items(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.2' => ['edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->test($user)->id]);
        $item = $order->items->sole();

        $this->collect($order, $user);

        $this->actingAs($user)->post("/laboratory/orders/{$order->id}/collect", [
            'item_ids' => [$item->id],
        ])->assertSessionHasErrors('collect');

        $this->assertSame(1, LabSample::count());
    }

    public function test_collect_validates_tenant_scoped_inputs(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.2' => ['edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->test($user)->id]);

        $foreignCompany = Company::factory()->create();
        $foreignItem = LabOrderItem::factory()->create(['company_id' => $foreignCompany->id]);
        $foreignMethod = CollectionMethod::factory()->create(['company_id' => $foreignCompany->id]);

        $this->actingAs($user)->post("/laboratory/orders/{$order->id}/collect", [
            'item_ids' => [$foreignItem->id],
        ])->assertSessionHasErrors('item_ids.0');

        $this->actingAs($user)->post("/laboratory/orders/{$order->id}/collect", [
            'item_ids' => [$order->items->first()->id],
            'collection_method_id' => $foreignMethod->id,
        ])->assertSessionHasErrors('collection_method_id');
    }

    public function test_receive_by_accession_and_by_row(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.2' => ['edit'], 'B6.3' => ['edit']]);
        $visit = $this->consulting($user);

        $s1 = $this->collect($this->orderOn($visit, $user, [$this->test($user)->id]), $user);
        $s2 = $this->collect($this->orderOn($visit, $user, [$this->test($user)->id]), $user);

        // Accession-scan path.
        $this->actingAs($user)->post('/laboratory/samples/receive', [
            'accession_number' => $s1->accession_number,
        ])->assertRedirect();
        $s1->refresh();
        $this->assertSame('received', $s1->status);
        $this->assertSame($user->id, $s1->received_by);
        $this->assertSame('received', $s1->items->sole()->status);

        // Row-button path.
        $this->actingAs($user)->post("/laboratory/samples/{$s2->id}/receive")->assertRedirect();
        $this->assertSame('received', $s2->fresh()->status);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'B6.3', 'record_type' => LabSample::class,
        ]);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'B6.3', 'record_type' => LabOrderItem::class,
        ]);
    }

    public function test_receive_refuses_wrong_state_and_unknown_accession(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.2' => ['edit'], 'B6.3' => ['edit']]);
        $visit = $this->consulting($user);
        $sample = $this->collect($this->orderOn($visit, $user, [$this->test($user)->id]), $user);

        $this->actingAs($user)->post('/laboratory/samples/receive', [
            'accession_number' => 'LAB-999999',
        ])->assertNotFound();

        $sample->update(['status' => 'received']);
        $this->actingAs($user)->post("/laboratory/samples/{$sample->id}/receive")
            ->assertSessionHasErrors('accession_number');
    }

    public function test_reject_requires_reason_and_rolls_items_to_ordered(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.2' => ['edit'], 'B6.4' => ['edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->test($user)->id]);
        $sample = $this->collect($order, $user);
        $item = $order->items->sole();
        $reason = RejectionReason::factory()->create([
            'company_id' => $user->company_id, 'name' => 'Hemolysed',
        ]);

        $this->actingAs($user)->post("/laboratory/samples/{$sample->id}/reject", [])
            ->assertSessionHasErrors('rejection_reason_id');

        $this->actingAs($user)->post("/laboratory/samples/{$sample->id}/reject", [
            'rejection_reason_id' => $reason->id,
            'note' => 'clotted in transit',
        ])->assertRedirect();

        $sample->refresh();
        $this->assertSame('rejected', $sample->status);
        $this->assertSame($reason->id, $sample->rejection_reason_id);
        $this->assertSame('clotted in transit', $sample->rejection_note);
        $this->assertSame($user->id, $sample->rejected_by);
        $this->assertSame('ordered', $item->fresh()->status);   // back on the draw list

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'B6.4', 'record_type' => LabSample::class,
        ]);

        // The item is recollectable — a second draw is a second tube.
        $recollect = $this->collect($order, $user);
        $this->assertNotSame($sample->accession_number, $recollect->accession_number);
        $this->assertSame('collected', $item->fresh()->status);
    }

    public function test_reject_refuses_second_time_and_in_progress(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.2' => ['edit'], 'B6.4' => ['edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->test($user)->id]);
        $sample = $this->collect($order, $user);
        $reason = RejectionReason::factory()->create(['company_id' => $user->company_id]);

        // Result work started on an item — the tube can no longer die.
        $order->items->sole()->update(['status' => 'resulted']);
        $this->actingAs($user)->post("/laboratory/samples/{$sample->id}/reject", [
            'rejection_reason_id' => $reason->id,
        ])->assertSessionHasErrors('reject');

        // Already rejected — second refuse errors cleanly.
        $order->items->sole()->update(['status' => 'collected']);
        $sample->update(['status' => 'rejected']);
        $this->actingAs($user)->post("/laboratory/samples/{$sample->id}/reject", [
            'rejection_reason_id' => $reason->id,
        ])->assertSessionHasErrors('reject');
    }

    public function test_label_renders_identifiers_and_audits_view(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.2' => ['edit', 'view']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->test($user)->id]);
        $sample = $this->collect($order, $user);

        $this->actingAs($user)->get("/laboratory/samples/{$sample->id}/label")
            ->assertInertia(fn ($page) => $page
                ->component('Laboratory/SampleLabel')
                ->where('sample.accession_number', $sample->accession_number)
                ->has('sample.tests', 1)
                ->where('patient.mrn', $visit->patient->mrn));

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'view', 'page_key' => 'B6.2', 'record_type' => LabSample::class,
        ]);
    }

    public function test_cross_tenant_rows_are_404(): void
    {
        $user = $this->makeUser();
        $this->grant($user, [
            'B6.2' => ['edit', 'view'], 'B6.3' => ['edit'], 'B6.4' => ['edit'],
        ]);
        $visit = $this->consulting($user);

        // Another branch of the same company — branch scope hides it.
        $other = $this->makeUser();
        $this->grant($other, ['B6.2' => ['edit']]);
        $foreignVisit = $this->consulting($other);
        TenantContext::set($other->company_id, $other->branch_id);
        $foreignOrder = $this->orderOn($foreignVisit, $other, [$this->test($other)->id]);
        $foreignSample = $this->collect($foreignOrder, $other);

        TenantContext::set($user->company_id, $user->branch_id);
        $this->actingAs($user)->post("/laboratory/orders/{$foreignOrder->id}/collect", [
            'item_ids' => $foreignOrder->items->pluck('id')->all(),
        ])->assertNotFound();
        $this->actingAs($user)->post("/laboratory/samples/{$foreignSample->id}/receive")
            ->assertNotFound();
        $this->actingAs($user)->post("/laboratory/samples/{$foreignSample->id}/reject", [
            'rejection_reason_id' => RejectionReason::factory()->create(['company_id' => $user->company_id])->id,
        ])->assertNotFound();
        $this->actingAs($user)->get("/laboratory/samples/{$foreignSample->id}/label")
            ->assertNotFound();

        // Accession scan can't reach across either — a foreign number
        // resolves to nothing under the branch scope.
        $this->actingAs($user)->post('/laboratory/samples/receive', [
            'accession_number' => $foreignSample->accession_number,
        ])->assertNotFound();
    }

    public function test_accessions_are_unique_across_collects(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.2' => ['edit']]);
        $visit = $this->consulting($user);

        $s1 = $this->collect($this->orderOn($visit, $user, [$this->test($user)->id]), $user);
        $s2 = $this->collect($this->orderOn($visit, $user, [$this->test($user)->id]), $user);
        $s3 = $this->collect($this->orderOn($visit, $user, [$this->test($user)->id]), $user);

        $this->assertCount(3, collect([$s1, $s2, $s3])->pluck('accession_number')->unique());
        $this->assertSame('LAB-000001', $s1->accession_number);
        $this->assertSame('LAB-000002', $s2->accession_number);
        $this->assertSame('LAB-000003', $s3->accession_number);
    }

    public function test_rejects_lane_takes_a_date_range(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B6.1' => ['view']]);

        $order = $this->orderOn($this->consulting($user), $user, [$this->test($user)->id]);

        TenantContext::set($user->company_id, $user->branch_id);
        $rejected = function ($at) use ($order, $user) {
            LabSample::factory()->create([
                'lab_order_id' => $order->id,
                'status' => 'rejected',
                'rejected_at' => $at,
                'rejected_by' => $user->id,
                'company_id' => $user->company_id,
                'branch_id' => $user->branch_id,
            ]);
        };
        $rejected(now()->subDays(5));
        $rejected(now());

        // Default — today only.
        $this->actingAs($user)->get('/laboratory')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Laboratory/Worklist')
                ->has('rejectedToday', 1));

        // A picked window widens the rejects lane; orders and the
        // bench stay live-state.
        $this->actingAs($user)->get('/laboratory'
            .'?from='.now()->subDays(5)->toDateString()
            .'&to='.now()->toDateString())
            ->assertInertia(fn ($page) => $page
                ->has('rejectedToday', 2)
                ->where('filters.from', now()->subDays(5)->toDateString())
                ->where('filters.to', now()->toDateString()));
    }
}
