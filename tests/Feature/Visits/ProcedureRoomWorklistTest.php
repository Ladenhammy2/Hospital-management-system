<?php

namespace Tests\Feature\Visits;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\Procedure;
use App\Models\ProcedureOrder;
use App\Models\ProcedureOrderItem;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Room;
use App\Models\User;
use App\Models\Visit;
use App\Services\ConsultationService;
use App\Services\VisitService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B4.6 — the procedure room worklist + desk verbs: ordered →
 *  scheduled → in_progress → done, pay-before-room at schedule AND
 *  start (B5.9↔B9), the consent gate, the room-overlap refusals, and
 *  the read-back stamps the chart surfaces. Every verb behind
 *  B4.6.edit (Z-1/Z-3), bindings re-verified post-tenant (S-7). */
class ProcedureRoomWorklistTest extends TestCase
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

    protected function proc(User $user, array $over = []): Procedure
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return Procedure::factory()->create(array_merge(['company_id' => $user->company_id], $over));
    }

    /** Order through the real endpoint — the bill posts inside it. */
    protected function orderOn(Visit $visit, User $user, array $procs, array $over = []): ProcedureOrder
    {
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/procedure-orders", array_merge([
            'priority' => 'routine',
            'procedures' => collect($procs)->map(fn ($p) => is_array($p) ? $p : ['procedure_id' => $p])->all(),
        ], $over))->assertRedirect();

        return ProcedureOrder::latest('id')->first();
    }

    protected function billOf(ProcedureOrder $order): ?Invoice
    {
        return Invoice::where('source_type', 'procedure_order')->where('source_id', $order->id)->first();
    }

    /** Settle the order's bill the sponsor way — payer ≠ patient never gates. */
    protected function sponsorPaper(ProcedureOrder $order): void
    {
        $this->billOf($order)->forceFill(['payer' => 'sponsor'])->save();
    }

    /** Settle the bill the cash way. */
    protected function cashSettle(ProcedureOrder $order): void
    {
        $bill = $this->billOf($order);
        $bill->forceFill(['status' => 'paid', 'paid_total' => $bill->total])->save();
    }

    protected function roomFor(User $user, string $type = 'procedure'): Room
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return Room::factory()->create(['company_id' => $user->company_id, 'room_type' => $type]);
    }

    protected function onlyItem(ProcedureOrder $order): ProcedureOrderItem
    {
        return $order->items()->sole();
    }

    public function test_worklist_lanes_render_under_b46_view(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['view', 'edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->proc($user, ['price' => 5000])->id]);
        $item = $this->onlyItem($order);

        $this->withoutVite();
        $this->actingAs($user)->get('/procedure-room')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Procedures/Worklist')
                ->has('lanes.unscheduled', 1)
                ->where('lanes.unscheduled.0.id', $item->id)
                ->where('lanes.unscheduled.0.payment_gate.status', 'unpaid')
                ->where('stats.unscheduled', 1)
                ->where('stats.booked', 0));
    }

    public function test_every_verb_denied_without_its_cap(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create']]); // doctor can order, not run the room
        $visit = $this->consulting($user);
        $item = $this->onlyItem($this->orderOn($visit, $user, [$this->proc($user, ['price' => 5000])->id]));

        $this->actingAs($user)->get('/procedure-room')->assertForbidden();
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/schedule",
            ['scheduled_for' => '+1 hour'])->assertForbidden();
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/unschedule")->assertForbidden();
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/start")->assertForbidden();
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/complete")->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B4.6']);
    }

    public function test_schedule_books_a_slot_on_a_room_and_audits(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->proc($user, ['price' => 5000])->id]);
        $item = $this->onlyItem($order);
        $room = $this->roomFor($user);
        $this->sponsorPaper($order);

        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/schedule", [
            'scheduled_for' => '+2 hours',
            'room_id' => $room->id,
        ])->assertRedirect();

        $item->refresh();
        $this->assertSame('scheduled', $item->status);
        $this->assertSame($room->id, $item->room_id);
        $this->assertSame($user->id, $item->scheduled_by);
        $this->assertNotNull($item->scheduled_for);
        $this->assertDatabaseHas('audit_entries',
            ['module' => 'procedures', 'page_key' => 'B4.6', 'action' => 'update']);
    }

    public function test_unpaid_bill_refuses_schedule_and_start(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->proc($user, ['price' => 5000])->id]);
        $item = $this->onlyItem($order);

        // The bill exists (posted at order) — unpaid refuses at schedule.
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/schedule", [
            'scheduled_for' => '+1 hour',
        ])->assertSessionHasErrors('payment');
        $this->assertSame('ordered', $item->fresh()->status);

        // …and refuses again at start — the gate doesn't skip a lane.
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/start")
            ->assertSessionHasErrors('payment');
        $this->assertSame('ordered', $item->fresh()->status);
    }

    public function test_cash_settled_bill_lets_the_room_proceed(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->proc($user, ['price' => 5000])->id]);
        $item = $this->onlyItem($order);
        $this->cashSettle($order);

        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/schedule", [
            'scheduled_for' => '+1 hour',
        ])->assertRedirect();
        $this->assertSame('scheduled', $item->fresh()->status);
    }

    public function test_booked_room_refuses_an_overlapping_slot(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit']]);
        $visit = $this->consulting($user);
        $room = $this->roomFor($user);
        $proc = $this->proc($user, ['price' => 5000, 'duration_minutes' => 60]);

        $first = $this->orderOn($visit, $user, [$proc->id]);
        $this->sponsorPaper($first);
        $this->actingAs($user)->post("/procedure-room/items/{$this->onlyItem($first)->id}/schedule", [
            'scheduled_for' => '2030-01-10 09:00', 'room_id' => $room->id,
        ])->assertRedirect();

        // Same room, 09:30 — inside the 60-minute window → refused.
        $second = $this->orderOn($visit, $user, [$proc->id]);
        $this->sponsorPaper($second);
        $this->actingAs($user)->post("/procedure-room/items/{$this->onlyItem($second)->id}/schedule", [
            'scheduled_for' => '2030-01-10 09:30', 'room_id' => $room->id,
        ])->assertSessionHasErrors('room_id');

        // Edge — 10:00 exactly is the half-open boundary: allowed.
        $this->actingAs($user)->post("/procedure-room/items/{$this->onlyItem($second)->id}/schedule", [
            'scheduled_for' => '2030-01-10 10:00', 'room_id' => $room->id,
        ])->assertRedirect();
        $this->assertSame('scheduled', $this->onlyItem($second)->fresh()->status);
    }

    public function test_non_procedure_room_type_is_refused(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->proc($user, ['price' => 5000])->id]);
        $item = $this->onlyItem($order);
        $consultRoom = $this->roomFor($user, 'consultation');
        $this->sponsorPaper($order);

        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/schedule", [
            'scheduled_for' => '+1 hour', 'room_id' => $consultRoom->id,
        ])->assertSessionHasErrors('room_id');
        $this->assertSame('ordered', $item->fresh()->status);
    }

    public function test_theatre_case_books_a_theatre_room(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user,
            [$this->proc($user, ['price' => 45000, 'theatre_required' => true])->id]);
        $item = $this->onlyItem($order);
        $theatre = $this->roomFor($user, 'theatre');
        $this->sponsorPaper($order);

        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/schedule", [
            'scheduled_for' => '+3 hours', 'room_id' => $theatre->id,
        ])->assertRedirect();
        $this->assertSame($theatre->id, $item->fresh()->room_id);
    }

    public function test_theatre_case_is_refused_on_a_treatment_room(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user,
            [$this->proc($user, ['price' => 45000, 'theatre_required' => true])->id]);
        $item = $this->onlyItem($order);
        $treatment = $this->roomFor($user, 'treatment');
        $this->sponsorPaper($order);

        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/schedule", [
            'scheduled_for' => '+3 hours', 'room_id' => $treatment->id,
        ])->assertSessionHasErrors('room_id');
        $this->assertSame('ordered', $item->fresh()->status);
    }

    public function test_regular_procedure_is_refused_on_a_theatre_room(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->proc($user, ['price' => 5000])->id]);
        $item = $this->onlyItem($order);
        $theatre = $this->roomFor($user, 'theatre');
        $this->sponsorPaper($order);

        // Theatre capacity stays for theatre cases — a dressing
        // doesn't book the OT.
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/schedule", [
            'scheduled_for' => '+1 hour', 'room_id' => $theatre->id,
        ])->assertSessionHasErrors('room_id');
        $this->assertSame('ordered', $item->fresh()->status);
    }

    public function test_unschedule_drops_the_slot_back_to_ordered(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->proc($user, ['price' => 5000])->id]);
        $item = $this->onlyItem($order);
        $room = $this->roomFor($user);
        $this->sponsorPaper($order);

        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/schedule", [
            'scheduled_for' => '+1 hour', 'room_id' => $room->id,
        ])->assertRedirect();
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/unschedule", [
            'reason' => 'room repainted',
        ])->assertRedirect();

        $item->refresh();
        $this->assertSame('ordered', $item->status);
        $this->assertNull($item->scheduled_for);
        $this->assertNull($item->room_id);

        // Dropping a non-booked line is a state error.
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/unschedule")
            ->assertSessionHasErrors('item');
    }

    public function test_start_from_booked_and_complete_rolls_the_parent(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->proc($user, ['price' => 5000])->id]);
        $item = $this->onlyItem($order);
        $this->sponsorPaper($order);

        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/schedule", [
            'scheduled_for' => '+1 hour',
        ])->assertRedirect();
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/start")->assertRedirect();

        $item->refresh();
        $this->assertSame('in_progress', $item->status);
        $this->assertSame($user->id, $item->started_by);
        $this->assertNotNull($item->started_at);
        $this->assertSame('in_progress', $order->fresh()->status);

        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/complete", [
            'perform_note' => 'uneventful — dressing applied',
        ])->assertRedirect();

        $item->refresh();
        $this->assertSame('done', $item->status);
        $this->assertSame($user->id, $item->performed_by);
        $this->assertSame('uneventful — dressing applied', $item->perform_note);
        $this->assertSame('completed', $order->fresh()->status);
    }

    public function test_unbooked_start_stamps_an_implicit_slot(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user, [$this->proc($user, ['price' => 5000])->id]);
        $item = $this->onlyItem($order);
        $this->sponsorPaper($order);

        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/start")->assertRedirect();

        $item->refresh();
        $this->assertSame('in_progress', $item->status);
        $this->assertNotNull($item->scheduled_for);   // implicit slot
        $this->assertSame($user->id, $item->scheduled_by);
    }

    public function test_consent_required_procedure_blocks_start_until_recorded(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit']]);
        $visit = $this->consulting($user);
        $order = $this->orderOn($visit, $user,
            [$this->proc($user, ['price' => 20000, 'consent_required' => true])->id]);
        $item = $this->onlyItem($order);
        $this->sponsorPaper($order);

        // No consent → refused.
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/start")
            ->assertSessionHasErrors('consent');
        $this->assertSame('ordered', $item->fresh()->status);

        // Consent recorded at booking carries forward to start.
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/schedule", [
            'scheduled_for' => '+1 hour',
            'consent_obtained' => true,
            'consent_note' => 'signed form on file',
        ])->assertRedirect();
        $item->refresh();
        $this->assertTrue((bool) $item->consent_obtained);
        $this->assertSame($user->id, $item->consent_by);

        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/start")->assertRedirect();
        $this->assertSame('in_progress', $item->fresh()->status);
    }

    public function test_foreign_tenant_item_404s(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['view', 'edit']]);
        $visit = $this->consulting($user);
        $item = $this->onlyItem($this->orderOn($visit, $user, [$this->proc($user, ['price' => 5000])->id]));

        $other = $this->makeUser(); // different company entirely
        $this->grant($other, ['B4.6' => ['view', 'edit']]);
        TenantContext::set($other->company_id, $other->branch_id);

        $this->actingAs($other)->post("/procedure-room/items/{$item->id}/schedule",
            ['scheduled_for' => '+1 hour'])->assertNotFound();
        $this->actingAs($other)->post("/procedure-room/items/{$item->id}/start")->assertNotFound();
        $this->actingAs($other)->post("/procedure-room/items/{$item->id}/complete")->assertNotFound();
    }

    public function test_legacy_unbilled_order_bills_at_first_room_action(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.9' => ['create'], 'B4.6' => ['edit']]);
        $visit = $this->consulting($user);

        // A pre-billing order — factory rows, no invoice yet.
        TenantContext::set($user->company_id, $user->branch_id);
        $order = ProcedureOrder::factory()->create([
            'encounter_id' => $visit->currentEncounter()->id,
            'ordered_by' => $user->id,
            'company_id' => $user->company_id,
            'branch_id' => $user->branch_id,
        ]);
        $item = ProcedureOrderItem::factory()->create([
            'procedure_order_id' => $order->id,
            'procedure_id' => $this->proc($user, ['price' => 8000])->id,
            'company_id' => $user->company_id,
            'branch_id' => $user->branch_id,
        ]);
        $this->assertNull($this->billOf($order));

        // Schedule raises the bill lazily, then the unpaid gate holds —
        // the payable invoice is left behind for the cashier.
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/schedule", [
            'scheduled_for' => '+1 hour',
        ])->assertSessionHasErrors('payment');

        $bill = $this->billOf($order);
        $this->assertNotNull($bill);
        $this->assertSame('unpaid', $bill->status);
        $this->assertEquals(8000.0, (float) $bill->total);
        $this->assertSame('ordered', $item->fresh()->status);
    }
}
