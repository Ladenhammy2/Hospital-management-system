<?php

namespace Tests\Feature\Inventory;

use App\Models\Branch;
use App\Models\Company;
use App\Models\ControlledDrugRegister;
use App\Models\Drug;
use App\Models\PharmacyStockMovement;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\StockAdjustmentReason;
use App\Models\StockTransfer;
use App\Models\Store;
use App\Models\User;
use App\Services\PharmacyStockService;
use App\Services\StockTransferService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** B10.7 — inter-store transfers: custody handoff between two stores.
 *  Source decrements FEFO at dispatch (transfer_out), destination
 *  credits at receive (transfer_in into the same batch identity),
 *  shortages post reasoned write-offs (I-5), receiver ≠ dispatcher
 *  unless B10.7S (Z-4), I-9 gates both ends. */
class StockTransferTest extends TestCase
{
    use RefreshDatabase;

    protected StockTransferService $svc;
    protected PharmacyStockService $stock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = app(StockTransferService::class);
        $this->stock = app(PharmacyStockService::class);
    }

    protected function makeUser(): User
    {
        $company = Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $branch = Branch::factory()->create(['company_id' => $company->id]);

        $user = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $user->forceFill(['company_id' => $company->id, 'branch_id' => $branch->id])->save();

        return $user;
    }

    protected function colleague(User $like): User
    {
        $user = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $user->forceFill(['company_id' => $like->company_id, 'branch_id' => $like->branch_id])->save();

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

    /** A store the actor is assigned to (I-9 strict). */
    protected function store(User $user, string $code = 'SRC'): Store
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $store = Store::factory()->create(['store_type' => 'pharmacy', 'active' => true]);
        $store->forceFill(['company_id' => $user->company_id, 'code' => $code])->save();
        $store->assignedUsers()->syncWithoutDetaching([$user->id]);

        return $store;
    }

    protected function drug(User $user, bool $controlled = false): Drug
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return Drug::factory()->create([
            'company_id' => $user->company_id, 'active' => true, 'controlled' => $controlled,
        ]);
    }

    /** Seed stock: batch $batchNo, $qty units at $cost into $store. */
    protected function seedStock(Store $store, Drug $drug, User $as, float $qty,
        string $batchNo = 'B-1', string $expiry = '2028-01-01', float $cost = 5.0): void
    {
        $this->stock->receive($store, $drug, [
            'quantity' => $qty, 'batch_no' => $batchNo,
            'expires_at' => $expiry, 'unit_cost' => $cost,
        ], $as);
    }

    protected function balance(Store $store, Drug $drug): float
    {
        return $this->stock->balanceFor($store, $drug);
    }

    protected function shortageReason(User $user): StockAdjustmentReason
    {
        $reason = new StockAdjustmentReason;
        $reason->forceFill([
            'company_id' => $user->company_id, 'code' => 'LOSS', 'name' => 'Transit loss', 'active' => true,
        ]);
        $reason->save();

        return $reason;
    }

    // ---------------- create ----------------

    /** Draft created: TRN minted, items stored, source membership
     *  enforced before the write. */
    public function test_create_draft(): void
    {
        $user = $this->makeUser();
        $src = $this->store($user);
        $dst = $this->store($user, 'DST');
        $drug = $this->drug($user);

        $t = $this->svc->createTransfer($src, $dst, [
            ['drug_id' => $drug->id, 'quantity' => 10],
        ], 'ward top-up', $user);

        $this->assertStringStartsWith('TRN-', $t->trn_number);
        $this->assertSame('draft', $t->status);
        $this->assertSame(1, $t->items()->count());
        $this->assertSame(10.0, (float) $t->items()->sole()->qty_requested);
    }

    /** Guards: same store, inactive dest, empty/zero lines, and
     *  unassigned-source all reject. */
    public function test_create_guards(): void
    {
        $user = $this->makeUser();
        $src = $this->store($user);
        $dst = $this->store($user, 'DST');
        $drug = $this->drug($user);

        try {
            $this->svc->createTransfer($src, $src, [['drug_id' => $drug->id, 'quantity' => 1]], null, $user);
            $this->fail('same-store transfer must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('destination_store_id', $e->errors());
        }
        try {
            $this->svc->createTransfer($src, $dst, [['drug_id' => $drug->id, 'quantity' => 0]], null, $user);
            $this->fail('zero qty must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('items', $e->errors());
        }

        $outsider = $this->colleague($user);
        try {
            $this->svc->createTransfer($src, $dst, [['drug_id' => $drug->id, 'quantity' => 1]], null, $outsider);
            $this->fail('unassigned user must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('store', $e->errors());
        }
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B10.7']);
    }

    // ---------------- dispatch ----------------

    /** Dispatch: FEFO legs post transfer_out at source; batch identity
     *  + cost flow onto the leg; status flips. */
    public function test_dispatch_posts_fefo_legs(): void
    {
        $user = $this->makeUser();
        $src = $this->store($user);
        $dst = $this->store($user, 'DST');
        $drug = $this->drug($user);
        // Two batches — FEFO must take the earlier expiry first.
        $this->seedStock($src, $drug, $user, 6, 'B-EARLY', '2027-01-01', 4.0);
        $this->seedStock($src, $drug, $user, 10, 'B-LATE', '2028-06-01', 6.0);

        $t = $this->svc->createTransfer($src, $dst, [['drug_id' => $drug->id, 'quantity' => 8]], null, $user);
        $t = $this->svc->dispatchTransfer($t, $user);

        $this->assertSame('dispatched', $t->status);
        $this->assertSame($user->id, $t->dispatched_by);
        $this->assertSame(16.0 - 8.0, $this->balance($src, $drug));

        $item = $t->items()->first();
        $this->assertSame(8.0, (float) $item->qty_dispatched);
        $legs = $item->legs()->orderBy('id')->get();
        $this->assertCount(2, $legs); // 6 from early + 2 from late
        $this->assertSame('B-EARLY', $legs[0]->batch_no);
        $this->assertSame(6.0, (float) $legs[0]->qty_dispatched);
        $this->assertSame('B-LATE', $legs[1]->batch_no);
        $this->assertSame(4.0, (float) $legs[0]->unit_cost);

        // The outward movements link their legs.
        $outs = PharmacyStockMovement::where('store_id', $src->id)->where('type', 'transfer_out')->get();
        $this->assertCount(2, $outs);
        $this->assertSame('stock_transfer_leg', $outs[0]->source_type);
        $this->assertEquals(-6.0, (float) $outs[0]->quantity);
    }

    /** Dispatching more than issuable stock fails atomically. */
    public function test_dispatch_insufficient_stock_fails(): void
    {
        $user = $this->makeUser();
        $src = $this->store($user);
        $dst = $this->store($user, 'DST');
        $drug = $this->drug($user);
        $this->seedStock($src, $drug, $user, 5);

        $t = $this->svc->createTransfer($src, $dst, [['drug_id' => $drug->id, 'quantity' => 7]], null, $user);
        try {
            $this->svc->dispatchTransfer($t, $user);
            $this->fail('over-stock dispatch must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('quantity', $e->errors());
        }
        $this->assertSame('draft', $t->fresh()->status);
        $this->assertSame(5.0, $this->balance($src, $drug)); // nothing moved
    }

    /** Non-drafts can't re-dispatch; unassigned users get denied+audit. */
    public function test_dispatch_guards(): void
    {
        $user = $this->makeUser();
        $src = $this->store($user);
        $dst = $this->store($user, 'DST');
        $drug = $this->drug($user);
        $this->seedStock($src, $drug, $user, 10);

        $t = $this->svc->createTransfer($src, $dst, [['drug_id' => $drug->id, 'quantity' => 5]], null, $user);
        $outsider = $this->colleague($user);
        try {
            $this->svc->dispatchTransfer($t, $outsider);
            $this->fail('unassigned dispatcher must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('store', $e->errors());
        }

        $this->svc->dispatchTransfer($t, $user);
        try {
            $this->svc->dispatchTransfer($t, $user);
            $this->fail('re-dispatch must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('transfer', $e->errors());
        }
    }

    // ---------------- receive ----------------

    /** Full receipt: destination gets the SAME batch identity + cost,
     *  transfer_in movements link the legs, status → received. */
    public function test_full_receipt(): void
    {
        $sender = $this->makeUser();
        $receiver = $this->colleague($sender);
        $src = $this->store($sender);
        $dst = $this->store($sender, 'DST');
        $dst->assignedUsers()->syncWithoutDetaching([$receiver->id]);
        $drug = $this->drug($sender);
        $this->seedStock($src, $drug, $sender, 10, 'B-MOVE', '2028-03-01', 7.5);

        $t = $this->svc->createTransfer($src, $dst, [['drug_id' => $drug->id, 'quantity' => 4]], null, $sender);
        $this->svc->dispatchTransfer($t, $sender);
        $t = $this->svc->receiveTransfer($t, [], null, null, $receiver);

        $this->assertSame('received', $t->status);
        $this->assertSame(4.0, $this->balance($dst, $drug));
        $this->assertSame(6.0, $this->balance($src, $drug));

        $leg = $t->items()->first()->legs()->sole();
        $this->assertSame(4.0, (float) $leg->qty_received);
        $this->assertNotNull($leg->destination_pharmacy_batch_id);

        // Batch identity + cost crossed stores.
        $destBatch = $leg->destinationBatch;
        $this->assertSame('B-MOVE', $destBatch->batch_no);
        $this->assertSame('2028-03-01', $destBatch->expires_at->toDateString());
        $this->assertSame(7.5, (float) $destBatch->unit_cost);

        $in = PharmacyStockMovement::where('store_id', $dst->id)->where('type', 'transfer_in')->sole();
        $this->assertSame('stock_transfer_leg', $in->source_type);
        $this->assertSame($leg->id, $in->source_id);
    }

    /** Z-4 — the dispatcher can't confirm their own shipment unless
     *  the role holds B10.7S; denial is audited outside the tx. */
    public function test_z4_receiver_must_differ(): void
    {
        $sender = $this->makeUser();
        $src = $this->store($sender);
        $dst = $this->store($sender, 'DST'); // sender assigned to BOTH
        $drug = $this->drug($sender);
        $this->seedStock($src, $drug, $sender, 10);

        $t = $this->svc->createTransfer($src, $dst, [['drug_id' => $drug->id, 'quantity' => 3]], null, $sender);
        $this->svc->dispatchTransfer($t, $sender);

        try {
            $this->svc->receiveTransfer($t, [], null, null, $sender);
            $this->fail('self-receipt must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('receipt', $e->errors());
        }
        $this->assertSame('dispatched', $t->fresh()->status);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied', 'page_key' => 'B10.7', 'user_id' => $sender->id,
        ]);

        // The B10.7S override holder CAN self-receive — still audited.
        $this->grant($sender, ['B10.7S' => ['approve']]);
        $sender = $sender->fresh(); // primaryRole relation caches — reload
        $t = $this->svc->receiveTransfer($t, [], null, null, $sender);
        $this->assertSame('received', $t->status);
    }

    /** Shortage: full dispatch posts in, the missing qty writes off at
     *  destination with an A8.22 reason; status → part_received. */
    public function test_shortage_writes_off_with_reason(): void
    {
        $sender = $this->makeUser();
        $receiver = $this->colleague($sender);
        $src = $this->store($sender);
        $dst = $this->store($sender, 'DST');
        $dst->assignedUsers()->syncWithoutDetaching([$receiver->id]);
        $drug = $this->drug($sender);
        $this->seedStock($src, $drug, $sender, 10, 'B-9');
        $reason = $this->shortageReason($sender);

        $t = $this->svc->createTransfer($src, $dst, [['drug_id' => $drug->id, 'quantity' => 10]], null, $sender);
        $this->svc->dispatchTransfer($t, $sender);
        $leg = $t->items()->first()->legs()->sole();

        // No reason → rejected.
        try {
            $this->svc->receiveTransfer($t, [$leg->id => 8], null, null, $receiver);
            $this->fail('shortage without reason must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('shortage_reason_id', $e->errors());
        }
        $this->assertSame('dispatched', $t->fresh()->status); // rolled back whole

        $t = $this->svc->receiveTransfer($t, [$leg->id => 8], $reason->id, null, $receiver);
        $this->assertSame('part_received', $t->status);

        // Ledger nets: dest +10 in, -2 shortage → 8 physical.
        $this->assertSame(8.0, $this->balance($dst, $drug));
        $writeoff = PharmacyStockMovement::where('store_id', $dst->id)->where('type', 'adjustment')->sole();
        $this->assertSame(-2.0, (float) $writeoff->quantity);
        $this->assertSame($reason->id, $writeoff->adjustment_reason_id);
        $this->assertSame($reason->id, $leg->fresh()->shortage_reason_id);
    }

    /** Receiving more than dispatched, negative, or on a wrong status
     *  all reject. */
    public function test_receive_guards(): void
    {
        $sender = $this->makeUser();
        $receiver = $this->colleague($sender);
        $src = $this->store($sender);
        $dst = $this->store($sender, 'DST');
        $dst->assignedUsers()->syncWithoutDetaching([$receiver->id]);
        $drug = $this->drug($sender);
        $this->seedStock($src, $drug, $sender, 10);

        $t = $this->svc->createTransfer($src, $dst, [['drug_id' => $drug->id, 'quantity' => 5]], null, $sender);

        // Still draft — can't receive.
        try {
            $this->svc->receiveTransfer($t, [], null, null, $receiver);
            $this->fail('draft receive must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('transfer', $e->errors());
        }

        $this->svc->dispatchTransfer($t, $sender);
        $leg = $t->items()->first()->legs()->sole();
        try {
            $this->svc->receiveTransfer($t, [$leg->id => 6], null, null, $receiver);
            $this->fail('over-receipt must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('legs', $e->errors());
        }
        try {
            $this->svc->receiveTransfer($t, [$leg->id => -1], null, null, $receiver);
            $this->fail('negative receipt must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('legs', $e->errors());
        }

        // A receiver not assigned to the destination is denied+audited.
        $outsider = $this->colleague($sender);
        try {
            $this->svc->receiveTransfer($t, [], null, null, $outsider);
            $this->fail('unassigned receiver must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('store', $e->errors());
        }
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied', 'page_key' => 'B10.7', 'user_id' => $outsider->id,
        ]);
    }

    /** Controlled drugs register both sides of the handoff (I-10). */
    public function test_controlled_drug_registers_both_sides(): void
    {
        $sender = $this->makeUser();
        $receiver = $this->colleague($sender);
        $src = $this->store($sender);
        $dst = $this->store($sender, 'DST');
        $dst->assignedUsers()->syncWithoutDetaching([$receiver->id]);
        $drug = $this->drug($sender, controlled: true);
        $this->seedStock($src, $drug, $sender, 10, 'B-C8');

        $t = $this->svc->createTransfer($src, $dst, [['drug_id' => $drug->id, 'quantity' => 3]], null, $sender);
        $this->svc->dispatchTransfer($t, $sender);
        $this->svc->receiveTransfer($t, [], null, null, $receiver);

        $this->assertSame(1, ControlledDrugRegister::where('store_id', $src->id)->where('type', 'transfer_out')->count());
        $this->assertSame(1, ControlledDrugRegister::where('store_id', $dst->id)->where('type', 'transfer_in')->count());
    }

    // ---------------- cancel ----------------

    /** Drafts cancel with a reason; dispatched stock can't. */
    public function test_cancel(): void
    {
        $user = $this->makeUser();
        $src = $this->store($user);
        $dst = $this->store($user, 'DST');
        $drug = $this->drug($user);
        $this->seedStock($src, $drug, $user, 10);

        $t = $this->svc->createTransfer($src, $dst, [['drug_id' => $drug->id, 'quantity' => 5]], null, $user);
        try {
            $this->svc->cancelTransfer($t, '  ', $user);
            $this->fail('blank reason must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reason', $e->errors());
        }

        $t = $this->svc->cancelTransfer($t, 'raised by mistake', $user);
        $this->assertSame('cancelled', $t->status);

        $t2 = $this->svc->createTransfer($src, $dst, [['drug_id' => $drug->id, 'quantity' => 2]], null, $user);
        $this->svc->dispatchTransfer($t2, $user);
        try {
            $this->svc->cancelTransfer($t2, 'too late', $user);
            $this->fail('dispatched cancel must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('transfer', $e->errors());
        }
    }

    // ---------------- HTTP ----------------

    /** Per-verb capabilities gate the routes; the index scopes rows to
     *  the actor's stores. */
    public function test_http_capabilities_and_scoping(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B10.7' => ['view']]);
        $src = $this->store($user);
        $dst = $this->store($user, 'DST');
        $drug = $this->drug($user);
        TenantContext::set($user->company_id, $user->branch_id);

        $this->actingAs($user)->get('/transfers')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Transfers/Index'));
        $this->actingAs($user)->get('/transfers/new')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Transfers/Form'));

        // View ≠ create.
        $this->actingAs($user)->post('/transfers', [
            'source_store_id' => $src->id, 'destination_store_id' => $dst->id,
            'items' => [['drug_id' => $drug->id, 'quantity' => 2]],
        ])->assertForbidden();

        // A transfer between stores the user belongs to NEITHER side
        // of is invisible in the worklist and 404s on show (strict I-9).
        $other = $this->colleague($user);
        $foreignSrc = Store::factory()->create(['store_type' => 'pharmacy', 'active' => true]);
        $foreignSrc->forceFill(['company_id' => $user->company_id])->save();
        $foreignSrc->assignedUsers()->syncWithoutDetaching([$other->id]);
        $foreignDst = Store::factory()->create(['store_type' => 'pharmacy', 'active' => true]);
        $foreignDst->forceFill(['company_id' => $user->company_id])->save();
        $foreignDst->assignedUsers()->syncWithoutDetaching([$other->id]);
        $foreign = $this->svc->createTransfer($foreignSrc, $foreignDst, [['drug_id' => $drug->id, 'quantity' => 1]], null, $other);

        $this->actingAs($user)->get("/transfers/{$foreign->id}")->assertNotFound();
    }

    /** The full chain over HTTP: create → dispatch → receive. */
    public function test_http_full_chain(): void
    {
        $sender = $this->makeUser();
        $receiver = $this->colleague($sender);
        $this->grant($sender, ['B10.7' => ['view', 'create', 'approve'], 'B8.6' => ['create']]);
        $this->grant($receiver, ['B10.7' => ['view', 'approve']]);
        $src = $this->store($sender);
        $dst = $this->store($sender, 'DST');
        $dst->assignedUsers()->syncWithoutDetaching([$receiver->id]);
        $drug = $this->drug($sender);
        $this->seedStock($src, $drug, $sender, 10, 'B-HTTP');
        TenantContext::set($sender->company_id, $sender->branch_id);

        $this->actingAs($sender)->post('/transfers', [
            'source_store_id' => $src->id, 'destination_store_id' => $dst->id,
            'items' => [['drug_id' => $drug->id, 'quantity' => 4]],
        ])->assertRedirect();
        $t = StockTransfer::sole();

        $this->actingAs($sender)->post("/transfers/{$t->id}/dispatch")->assertRedirect();
        $this->assertSame('dispatched', $t->fresh()->status);

        // Z-4 — sender can't receive own dispatch (no B10.7S).
        $this->actingAs($sender)->post("/transfers/{$t->id}/receive", ['legs' => []])
            ->assertSessionHasErrors('receipt');

        $this->actingAs($receiver)->post("/transfers/{$t->id}/receive", ['legs' => []])
            ->assertRedirect();
        $this->assertSame('received', $t->fresh()->status);
        $this->assertSame(4.0, $this->balance($dst, $drug));
    }

    /** The register takes an optional from/to window on entry date —
     *  unset stays latest-first. */
    public function test_index_honours_a_date_range(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B10.7' => ['view']]);
        $src = $this->store($user);
        $dst = $this->store($user, 'DST');
        $drug = $this->drug($user);
        TenantContext::set($user->company_id, $user->branch_id);

        $t = $this->svc->createTransfer($src, $dst, [
            ['drug_id' => $drug->id, 'quantity' => 4],
        ], 'old top-up', $user);
        $t->created_at = now()->subDays(6);
        $t->save();

        $from = now()->subDays(7)->toDateString();
        $to = now()->subDays(5)->toDateString();

        $this->actingAs($user)->get('/transfers')
            ->assertInertia(fn ($p) => $p->has('transfers', 1));
        $this->actingAs($user)->get('/transfers?from='.now()->toDateString())
            ->assertInertia(fn ($p) => $p->has('transfers', 0));
        $this->actingAs($user)->get("/transfers?from={$from}&to={$to}")
            ->assertInertia(fn ($p) => $p->has('transfers', 1)->where('filters.from', $from));
    }
}
