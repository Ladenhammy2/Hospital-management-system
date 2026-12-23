<?php

namespace Tests\Feature\Visits;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\Procedure;
use App\Models\ProcedureOrder;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\Visit;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B4.7 — the walk-in procedure request: a patient straight off the
 *  street gets a billed procedure requisition through a shell visit +
 *  encounter (created `in_consultation`, completed once the order
 *  posts — open_key releases so the patient can check in again).
 *  The item lands in the room worklist's to-schedule lane under the
 *  same pay-first gate as a consult order; a pending request voids
 *  with its untouched bill. */
class ProcedureWalkInTest extends TestCase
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

    protected function proc(User $user, array $over = []): Procedure
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return Procedure::factory()->create(array_merge(
            ['company_id' => $user->company_id], $over));
    }

    protected function patient(User $user, array $over = []): Patient
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return Patient::factory()->create(array_merge(
            ['company_id' => $user->company_id, 'branch_id' => $user->branch_id], $over));
    }

    /** POST helper — a walk-in request for a registered patient. */
    protected function request(User $user, Patient $patient, array $procs, array $over = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($user)->post('/procedure-room/walk-in', array_merge([
            'buyer_type' => 'patient',
            'patient_id' => $patient->id,
            'priority' => 'routine',
            'procedures' => collect($procs)->map(fn ($t) => is_array($t) ? $t : ['procedure_id' => $t])->all(),
        ], $over));
    }

    /** POST helper — a request for an anonymous walk-in (no file). */
    protected function anonRequest(User $user, array $procs, array $over = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($user)->post('/procedure-room/walk-in', array_merge([
            'buyer_type' => 'walkin',
            'buyer_first_name' => 'John',
            'buyer_last_name' => 'Otieno',
            'buyer_gender_id' => \App\Models\Gender::factory()
                ->create(['company_id' => $user->company_id, 'name' => 'Male'])->id,
            'buyer_age' => 40,
            'priority' => 'routine',
            'procedures' => collect($procs)->map(fn ($t) => is_array($t) ? $t : ['procedure_id' => $t])->all(),
        ], $over));
    }

    protected function billOf(ProcedureOrder $order): ?Invoice
    {
        return Invoice::where('source_type', 'procedure_order')->where('source_id', $order->id)->first();
    }

    public function test_request_creates_shell_visit_billed_order_and_closes(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B4.7' => ['view', 'create']]);
        $patient = $this->patient($user);
        $proc = $this->proc($user, ['price' => 25000]);

        $this->request($user, $patient, [[
            'procedure_id' => $proc->id, 'site' => 'left forearm', 'anesthesia' => 'local',
        ]])->assertRedirect();

        $order = ProcedureOrder::sole();
        $visit = $order->encounter->visit;

        // The shell did its job: lineage exists, lifecycle is closed.
        $this->assertSame('walk_in', $visit->visit_type);
        $this->assertSame('completed', $visit->status);
        $this->assertNull($visit->open_key);                       // patient can check in again
        $this->assertNull($order->encounter->doctor_profile_id);   // desk-originated marker
        $this->assertNotNull($order->encounter->ended_at);         // encounter closed with the visit
        $this->assertSame('ordered', $order->items->sole()->status);
        $this->assertSame('left forearm', $order->items->sole()->site);
        $this->assertSame('local', $order->items->sole()->anesthesia);

        // The bill posted inside the same write (B5.9↔B9).
        $bill = $this->billOf($order);
        $this->assertNotNull($bill);
        $this->assertSame('unpaid', $bill->status);
        $this->assertSame($patient->id, $bill->patient_id);
        $this->assertEquals(25000.0, (float) $bill->total);

        // Audit tells the whole story under the desk key.
        $this->assertDatabaseHas('audit_entries', [
            'page_key' => 'B4.7', 'action' => 'create',
        ]);
    }

    /** One request carries several procedures — every line becomes
     *  an order item and the bill totals the whole order. */
    public function test_request_with_multiple_procedures_creates_every_line(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B4.7' => ['view', 'create']]);
        $patient = $this->patient($user);
        $a = $this->proc($user, ['price' => 25000]);
        $b = $this->proc($user, ['price' => 35000]);
        $c = $this->proc($user, ['price' => 60000]);

        $this->request($user, $patient, [
            ['procedure_id' => $a->id, 'site' => 'left hand'],
            ['procedure_id' => $b->id],
            ['procedure_id' => $c->id, 'anesthesia' => 'sedation'],
        ])->assertRedirect();

        $order = ProcedureOrder::sole();
        $this->assertSame(3, $order->items()->count());
        $this->assertSame(['left hand', null, null],
            $order->items->pluck('site')->all());
        $this->assertSame([null, null, 'sedation'],
            $order->items->pluck('anesthesia')->all());

        // One bill for the whole order — the desk gate covers it all.
        $bill = $this->billOf($order);
        $this->assertSame(3, $bill->items()->count());
        $this->assertEquals(120000.0, (float) $bill->total);
    }

    /** The same procedure twice is legal when the sites differ — the
     *  (procedure, site) pair is the uniqueness key, not the procedure. */
    public function test_same_procedure_on_different_sites_is_allowed(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B4.7' => ['view', 'create']]);
        $patient = $this->patient($user);
        $proc = $this->proc($user, ['price' => 25000]);

        $this->request($user, $patient, [
            ['procedure_id' => $proc->id, 'site' => 'left forearm'],
            ['procedure_id' => $proc->id, 'site' => 'right forearm'],
        ])->assertRedirect();

        $order = ProcedureOrder::sole();
        $this->assertSame(2, $order->items()->count());
        $this->assertSame(['left forearm', 'right forearm'], $order->items->pluck('site')->all());
        $this->assertEquals(50000.0, (float) $this->billOf($order)->total);
    }

    /** …but identical (procedure, site) pairs are a true duplicate —
     *  refused, no half-written order. */
    public function test_same_procedure_same_site_is_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B4.7' => ['view', 'create']]);
        $patient = $this->patient($user);
        $proc = $this->proc($user);

        $this->request($user, $patient, [
            ['procedure_id' => $proc->id, 'site' => 'left forearm'],
            ['procedure_id' => $proc->id, 'site' => 'left forearm'],
        ])->assertSessionHasErrors('procedures');

        $this->assertSame(0, ProcedureOrder::count());
        $this->assertSame(0, Visit::count());
    }

    public function test_patient_can_check_in_again_after_the_shell_closes(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B4.7' => ['view', 'create']]);
        $patient = $this->patient($user);

        $this->request($user, $patient, [$this->proc($user)->id])->assertRedirect();

        // open_key released — a second request for the same patient works.
        $this->request($user, $patient, [$this->proc($user)->id])->assertRedirect();
        $this->assertSame(2, ProcedureOrder::count());
    }

    public function test_patient_on_an_open_visit_is_refused(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B4.7' => ['view', 'create']]);
        $patient = $this->patient($user);
        TenantContext::set($user->company_id, $user->branch_id);
        Visit::factory()->create([ // a live visit holds open_key
            'patient_id' => $patient->id,
            'status' => 'waiting_doctor',
            'open_key' => $patient->id,
            'company_id' => $user->company_id,
            'branch_id' => $user->branch_id,
        ]);

        $this->request($user, $patient, [$this->proc($user)->id])
            ->assertSessionHasErrors('patient_id');
        $this->assertSame(0, ProcedureOrder::count());
    }

    public function test_walk_in_item_lands_in_the_to_schedule_lane_pay_gated(): void
    {
        $user = $this->makeUser();
        $this->grant($user, [
            'B4.6' => ['view', 'edit'],
            'B4.7' => ['view', 'create'],
        ]);
        $patient = $this->patient($user);
        $proc = $this->proc($user, ['price' => 700]);

        $this->request($user, $patient, [$proc->id])->assertRedirect();
        $item = ProcedureOrder::sole()->items->sole();

        // The worklist surfaces it in to-schedule with the pay gate.
        $this->actingAs($user)->get('/procedure-room')
            ->assertInertia(fn ($page) => $page
                ->component('Procedures/Worklist')
                ->has('lanes.unscheduled', 1)
                ->where('lanes.unscheduled.0.id', $item->id)
                ->where('lanes.unscheduled.0.payment_gate.status', 'unpaid'));

        // Unpaid → start refuses.
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/start", [])
            ->assertSessionHasErrors('payment');

        // Settled → it runs.
        $bill = $this->billOf($item->order);
        $bill->forceFill(['status' => 'paid', 'paid_total' => $bill->total])->save();
        $this->actingAs($user)->post("/procedure-room/items/{$item->id}/start", [])
            ->assertRedirect();
        $this->assertSame('in_progress', $item->fresh()->status);
    }

    /** Anonymous buyer — no patients row, the order carries the
     *  captured name like the imaging desk's buyer_*. */
    public function test_anonymous_walk_in_buyer_request(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B4.7' => ['view', 'create']]);
        $proc = $this->proc($user, ['price' => 1200]);

        $this->anonRequest($user, [$proc->id])->assertRedirect();

        $order = ProcedureOrder::sole();
        $visit = $order->encounter->visit;

        $this->assertNull($visit->patient_id);          // no file exists
        $this->assertNull($visit->open_key);
        $this->assertSame('completed', $visit->status);
        $this->assertSame('John Otieno', $order->buyer_name);
        $this->assertSame('John', $order->buyer_first_name);
        $this->assertSame('Otieno', $order->buyer_last_name);
        $this->assertSame(40, $order->buyer_age);
        $this->assertNotNull($order->buyer_gender_id);

        // The bill still posted — patient_id NULL, the pay gate holds.
        $bill = $this->billOf($order);
        $this->assertNotNull($bill);
        $this->assertNull($bill->patient_id);
        $this->assertSame('unpaid', $bill->status);
        $this->assertEquals(1200.0, (float) $bill->total);

        // No patients row was fabricated.
        $this->assertSame(0, Patient::count());
    }

    public function test_anonymous_request_requires_buyer_identity(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B4.7' => ['view', 'create']]);

        $this->actingAs($user)->post('/procedure-room/walk-in', [
            'buyer_type' => 'walkin',
            'priority' => 'routine',
            'procedures' => [['procedure_id' => $this->proc($user)->id]],
        ])->assertSessionHasErrors(['buyer_first_name', 'buyer_last_name', 'buyer_gender_id']);
        $this->assertSame(0, ProcedureOrder::count());
    }

    public function test_patient_request_requires_patient_id(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B4.7' => ['view', 'create']]);

        $this->actingAs($user)->post('/procedure-room/walk-in', [
            'buyer_type' => 'patient',
            'priority' => 'routine',
            'procedures' => [['procedure_id' => $this->proc($user)->id]],
        ])->assertSessionHasErrors('patient_id');
        $this->assertSame(0, ProcedureOrder::count());
    }

    /** Anonymous orders reach the desk + the till under the buyer's
     *  name — the worklist cell and the cashier row resolve buyer_*. */
    public function test_anonymous_order_surfaces_by_buyer_name(): void
    {
        $user = $this->makeUser();
        $this->grant($user, [
            'B4.6' => ['view'],
            'B4.7' => ['view', 'create'], 'B9.3' => ['view'],
        ]);
        $this->anonRequest($user, [$this->proc($user, ['price' => 700])->id]);
        $order = ProcedureOrder::sole();

        // Worklist — buyer name stands in for the patient cell.
        $this->actingAs($user)->get('/procedure-room')
            ->assertInertia(fn ($page) => $page
                ->component('Procedures/Worklist')
                ->where('lanes.unscheduled.0.patient.name', 'John Otieno')
                ->where('lanes.unscheduled.0.patient.walkin', true)
                ->where('lanes.unscheduled.0.patient.sex', 'Male')
                ->where('lanes.unscheduled.0.patient.age', '40y'));

        // Cashier — the invoice surfaces by buyer name (B9.3 feed).
        $this->actingAs($user)->get('/payments')
            ->assertInertia(fn ($page) => $page
                ->where('rows.0.patient', 'John Otieno')
                ->where('rows.0.source', 'procedure_order'));
    }

    public function test_desk_void_cancels_order_and_untouched_bill(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B4.7' => ['view', 'create', 'void']]);
        $patient = $this->patient($user);

        $this->request($user, $patient, [$this->proc($user, ['price' => 500])->id]);
        $order = ProcedureOrder::sole();

        // The shell encounter is already closed — the desk void must
        // not trip the consult-finality guard.
        $this->assertNotNull($order->encounter->ended_at);
        $this->actingAs($user)->post("/procedure-room/walk-in/{$order->id}/cancel", [
            'reason' => 'patient left',
        ])->assertRedirect();

        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame('cancelled', $this->billOf($order)->fresh()->status);
    }

    public function test_consult_order_cannot_be_voided_through_the_desk_route(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B4.7' => ['void'], 'B5.9' => ['create']]);
        $patient = $this->patient($user);
        TenantContext::set($user->company_id, $user->branch_id);

        // A consult-origin order (encounter carries a doctor) — not a
        // desk request, so the B4.7 cancel route refuses it.
        $visit = Visit::factory()->create([
            'patient_id' => $patient->id, 'visit_type' => 'walk_in',
            'status' => 'in_consultation', 'open_key' => $patient->id,
            'doctor_profile_id' => null,
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        $encounter = \App\Models\Encounter::factory()->create([
            'visit_id' => $visit->id,
            'doctor_profile_id' => \App\Models\DoctorProfile::factory()
                ->create(['company_id' => $user->company_id])->id,
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        $order = ProcedureOrder::factory()->create([
            'encounter_id' => $encounter->id, 'ordered_by' => $user->id,
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);

        $this->actingAs($user)->post("/procedure-room/walk-in/{$order->id}/cancel")
            ->assertNotFound();
        $this->assertSame('ordered', $order->fresh()->status);
    }

    public function test_routes_deny_without_b47(): void
    {
        $user = $this->makeUser();
        $this->grant($user, []); // no pages
        $patient = $this->patient($user);

        $this->actingAs($user)->get('/procedure-room/walk-in')->assertForbidden();
        $this->actingAs($user)->get('/procedure-room/walk-in/procedures?q=dress')->assertForbidden();
        $this->request($user, $patient, [$this->proc($user)->id])->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B4.7']);
    }
}
