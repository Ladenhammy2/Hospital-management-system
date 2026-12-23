<?php

namespace Tests\Feature\Pharmacy;

use App\Models\AuditEntry;
use App\Models\Branch;
use App\Models\Company;
use App\Models\ControlledDrugRegister;
use App\Models\Dispensation;
use App\Models\Drug;
use App\Models\DrugPrice;
use App\Models\Encounter;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\PharmacyBatch;
use App\Models\PharmacyStockMovement;
use App\Models\Prescription;
use App\Models\PrescriptionItem;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\StockAdjustmentReason;
use App\Models\StockReturnReason;
use App\Models\Store;
use App\Models\User;
use App\Services\DispensingService;
use App\Services\PharmacyStockService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** B8 — the dispensing safety battery: FEFO/expiry/negative guards,
 *  double-dispense race, I-4 atomicity, substitution pricing+audit,
 *  controlled double-signature + register math, returns, price SoD,
 *  pay-first flow, and cross-branch scoping (S-19). */
class DispensingTest extends TestCase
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

    /** The branch's pharmacy store — no facilities link = unrestricted
     *  (forBranch's "available everywhere" semantics). The actor is
     *  attached to it — I-9 strict denies unassigned users. */
    protected function pharmacyStore(User $user): Store
    {
        $store = Store::factory()->create([
            'company_id' => $user->company_id,
            'store_type' => 'pharmacy',
            'active' => true,
            'allow_negative' => false,
        ]);
        $store->assignedUsers()->syncWithoutDetaching([$user->id]);

        return $store;
    }

    /** F-6 — dispensing pay-first counts as cashiering: the dispenser
     *  collecting cash needs an open till (ChargeService rejects
     *  recordPayment without one). */
    protected function openShift(User $user): void
    {
        TenantContext::set($user->company_id, $user->branch_id);
        app(\App\Services\CashierShiftService::class)->openShift($user, 0);
    }

    protected function stock(User $user, Drug $drug, float $qty, array $over = []): PharmacyBatch
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $store = $this->pharmacyStore($user);
        $svc = app(PharmacyStockService::class);
        $svc->receive($store, $drug, array_merge([
            'quantity' => $qty, 'batch_no' => 'B1',
            'expires_at' => now()->addYear()->toDateString(),
        ], $over), $user);

        return PharmacyBatch::where('store_id', $store->id)->where('drug_id', $drug->id)
            ->where('batch_no', 'B1')->firstOrFail();
    }

    protected function signedRx(User $user, Drug $drug, float $qty = 5): PrescriptionItem
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $patient = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        $visit = \App\Models\Visit::factory()->create([
            'patient_id' => $patient->id,
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        $encounter = Encounter::factory()->create([
            'visit_id' => $visit->id,
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        $rx = Prescription::factory()->create([
            'encounter_id' => $encounter->id,
            'prescriber_id' => $user->id,
            'status' => 'signed',
            'signed_by' => $user->id,
            'signed_at' => now(),
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);

        return PrescriptionItem::factory()->create([
            'prescription_id' => $rx->id,
            'drug_id' => $drug->id,
            'quantity' => $qty,
            'dispensed_qty' => 0,
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
    }

    /** Pay-before-dispense — settle the Rx's meds bill the way a
     *  cashier does (F-6: inside an open shift). Call AFTER price rows
     *  exist; a zero-total bill settles itself. */
    protected function settleRxBill(Prescription $rx, User $user): \App\Models\Invoice
    {
        $charges = app(\App\Services\ChargeService::class);
        $bill = $charges->billPrescription($rx->fresh(), $user);
        if ($bill && $bill->status !== 'paid') {
            if (! \App\Models\CashierShift::where('cashier_id', $user->id)
                ->where('status', 'open')->exists()) {
                $this->openShift($user);
            }
            $charges->recordPayment($bill->fresh(), (float) $bill->total, 'cash', $user);
        }

        return $bill->fresh();
    }

    /** I-4 — dispense posts the movement AND the charge atomically. */
    public function test_dispense_posts_stock_and_invoice_atomically(): void
    {
        $user = $this->makeUser();
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        $this->stock($user, $drug, 20);
        $rxItem = $this->signedRx($user, $drug, 5);
        // Priced so the meds bill carries a real outstanding total.
        DrugPrice::create([
            'drug_id' => $drug->id, 'price' => 25,
            'effective_from' => now()->subDay()->toDateString(),
            'status' => 'approved', 'approved_by' => $user->id, 'approved_at' => now(),
        ]);
        $this->settleRxBill($rxItem->prescription, $user);

        $disp = app(DispensingService::class)->dispensePrescription(
            $rxItem->prescription,
            [['rx_item_id' => $rxItem->id, 'quantity' => 5]],
            [], $user
        );

        $this->assertSame('completed', $disp->status);
        $this->assertStringStartsWith('DSP-', $disp->dispensation_number);

        // Movement ledger: −5 against the batch.
        $this->assertSame(-5.0, (float) PharmacyStockMovement::where('drug_id', $drug->id)
            ->where('type', 'dispense')->sum('quantity'));

        // The bill is the signing-time Rx bill — settled, one line;
        // dispensing moves no money and posts no second invoice.
        $invoice = Invoice::where('source_type', 'prescription')
            ->where('source_id', $rxItem->prescription_id)->firstOrFail();
        $this->assertSame('paid', $invoice->status);
        $this->assertSame(125.0, (float) $invoice->total);
        $this->assertNull(Invoice::where('source_type', 'dispensation')
            ->where('source_id', $disp->id)->first());

        // Rx rolled up.
        $this->assertSame('dispensed', $rxItem->prescription->fresh()->status);
        $this->assertSame(5.0, (float) $rxItem->fresh()->dispensed_qty);

        // Audit trail: dispensation + movement entries exist.
        $this->assertTrue(AuditEntry::where('module', 'pharmacy')->where('page_key', 'B8.2')->exists());
        $this->assertTrue(AuditEntry::where('module', 'pharmacy')->where('page_key', 'B8.6')->exists());
    }

    /** I-2 — FEFO draws the earliest-expiry batch; expired batches are
     *  never issuable even with balance. */
    public function test_fefo_picks_earliest_expiry_and_skips_expired(): void
    {
        $user = $this->makeUser();
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        $store = $this->pharmacyStore($user);
        $svc = app(PharmacyStockService::class);
        TenantContext::set($user->company_id, $user->branch_id);

        // Later-expiry batch received first — FEFO must still order by date.
        $svc->receive($store, $drug, ['quantity' => 10, 'batch_no' => 'LATE',
            'expires_at' => now()->addYear()->toDateString()], $user);
        $svc->receive($store, $drug, ['quantity' => 4, 'batch_no' => 'EARLY',
            'expires_at' => now()->addMonth()->toDateString()], $user);
        $svc->receive($store, $drug, ['quantity' => 99, 'batch_no' => 'DEAD',
            'expires_at' => now()->subDay()->toDateString()], $user); // expired — 99 ignored

        $picks = $svc->fefoPicks($store, $drug, 8);
        $this->assertSame('EARLY', $picks[0]['batch']->batch_no);
        $this->assertSame(4.0, (float) $picks[0]['quantity']);
        $this->assertSame('LATE', $picks[1]['batch']->batch_no);
        $this->assertSame(4.0, (float) $picks[1]['quantity']);

        // Issuable balance excludes the expired 99.
        $this->assertSame(14.0, $svc->issuableBalance($store, $drug));

        // Asking for more than issuable stock throws.
        $this->expectException(ValidationException::class);
        $svc->fefoPicks($store, $drug, 15);
    }

    /** I-3 + double-dispense race (T-3): the second dispense of the
     *  same line hits the locked remainder check and fails. */
    public function test_double_dispense_and_over_issue_are_rejected(): void
    {
        $user = $this->makeUser();
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        $this->stock($user, $drug, 20);
        $rxItem = $this->signedRx($user, $drug, 5);
        $svc = app(DispensingService::class);

        $svc->dispensePrescription($rxItem->prescription,
            [['rx_item_id' => $rxItem->id, 'quantity' => 5]], [], $user);

        // Second attempt — either the Rx status gate (dispensed) or the
        // locked remainder check fires; both are valid rejections.
        try {
            $svc->dispensePrescription($rxItem->prescription->fresh(),
                [['rx_item_id' => $rxItem->id, 'quantity' => 1]], [], $user);
            $this->fail('Second dispense should have been rejected');
        } catch (ValidationException $e) {
            $this->assertNotEmpty($e->errors());
        }

        // Over-issue on a fresh Rx: qty 8 prescribed, try 9.
        $rxItem2 = $this->signedRx($user, $drug, 8);
        $this->expectException(ValidationException::class);
        $svc->dispensePrescription($rxItem2->prescription,
            [['rx_item_id' => $rxItem2->id, 'quantity' => 9]], [], $user);
    }

    /** I-3 — stock can't go negative (allow_negative off). */
    public function test_negative_stock_is_rejected(): void
    {
        $user = $this->makeUser();
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        $this->stock($user, $drug, 3);
        $rxItem = $this->signedRx($user, $drug, 5); // prescribes 5, only 3 on hand

        $this->expectException(ValidationException::class);
        app(DispensingService::class)->dispensePrescription($rxItem->prescription,
            [['rx_item_id' => $rxItem->id, 'quantity' => 5]], [], $user);
    }

    /** Controlled drugs: missing witness → denied; self → denied;
     *  valid second signature → register row with running balance. */
    public function test_controlled_requires_verified_second_signature(): void
    {
        $user = $this->makeUser();
        $witness = $this->colleague($user);
        $drug = Drug::factory()->controlled()->create(['company_id' => $user->company_id, 'active' => true]);
        $this->stock($user, $drug, 10);
        $rxItem = $this->signedRx($user, $drug, 2);
        $svc = app(DispensingService::class);

        // No witness.
        try {
            $svc->dispensePrescription($rxItem->prescription,
                [['rx_item_id' => $rxItem->id, 'quantity' => 2]], [], $user);
            $this->fail('Witness required for controlled drug');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('witness_id', $e->errors());
        }

        // Self as witness — Z-4 denied.
        try {
            $svc->dispensePrescription($rxItem->prescription,
                [['rx_item_id' => $rxItem->id, 'quantity' => 2]],
                ['witness_id' => $user->id, 'witness_password' => 'Str0ng!Passw0rd'], $user);
            $this->fail('Self-witness must be rejected');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('witness_id', $e->errors());
        }

        // Wrong witness password — denied audit survives the rollback.
        try {
            $svc->dispensePrescription($rxItem->prescription,
                [['rx_item_id' => $rxItem->id, 'quantity' => 2]],
                ['witness_id' => $witness->id, 'witness_password' => 'wrong'], $user);
            $this->fail('Bad witness password must be rejected');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('witness_password', $e->errors());
        }
        $this->assertTrue(AuditEntry::where('action', 'denied')->where('page_key', 'B8.2')->exists());

        // Valid second signature → dispenses + I-10 register row.
        $disp = $svc->dispensePrescription($rxItem->prescription->fresh(),
            [['rx_item_id' => $rxItem->id, 'quantity' => 2]],
            ['witness_id' => $witness->id, 'witness_password' => 'Str0ng!Passw0rd'], $user);

        $this->assertSame($witness->id, $disp->witness_id);

        // I-10 — the receipt leg is registered too (hook covers all movements).
        $receiptRow = ControlledDrugRegister::where('drug_id', $drug->id)
            ->where('type', 'receipt')->firstOrFail();
        $this->assertSame(10.0, (float) $receiptRow->quantity);
        $this->assertSame(10.0, (float) $receiptRow->balance_after);

        $row = ControlledDrugRegister::where('drug_id', $drug->id)
            ->where('type', 'dispense')->firstOrFail();
        $this->assertSame(-2.0, (float) $row->quantity);
        $this->assertSame(8.0, (float) $row->balance_after); // 10 − 2
        $this->assertSame($witness->id, $row->witness_id);
    }

    /** B8.4 — substitution needs a reason, prices the dispensed drug,
     *  and audits old→new. */
    public function test_substitution_prices_dispensed_drug_and_audits(): void
    {
        $user = $this->makeUser();
        $prescribed = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        $substitute = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        $this->stock($user, $substitute, 10);
        $rxItem = $this->signedRx($user, $prescribed, 3);

        // Approved price on the substitute.
        DrugPrice::create([
            'drug_id' => $substitute->id, 'price' => 42.50,
            'effective_from' => now()->subDay()->toDateString(),
            'status' => 'approved', 'approved_by' => $user->id, 'approved_at' => now(),
        ]);

        // Missing reason → rejected.
        try {
            app(DispensingService::class)->dispensePrescription($rxItem->prescription,
                [['rx_item_id' => $rxItem->id, 'quantity' => 3, 'substitute_drug_id' => $substitute->id]],
                [], $user);
            $this->fail('Substitution without reason must be rejected');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('substitution_reason', $e->errors());
        }

        $disp = app(DispensingService::class)->dispensePrescription($rxItem->prescription->fresh(),
            [['rx_item_id' => $rxItem->id, 'quantity' => 3,
                'substitute_drug_id' => $substitute->id, 'substitution_reason' => 'Prescribed drug out of stock']],
            [], $user);

        $item = $disp->items->first();
        $this->assertSame($substitute->id, $item->drug_id);
        $this->assertSame(42.50, (float) $item->unit_price);
        $this->assertSame(127.50, (float) $item->line_total);
        $this->assertSame('Prescribed drug out of stock', $item->substitution_reason);

        $this->assertTrue(AuditEntry::where('module', 'pharmacy')->where('page_key', 'B8.4')->exists());
        // The prescribed drug's stock untouched; substitute drawn.
        $this->assertSame(0.0, (float) PharmacyStockMovement::where('drug_id', $prescribed->id)->sum('quantity'));
        $this->assertSame(7.0, (float) PharmacyStockMovement::where('drug_id', $substitute->id)->sum('quantity'));
    }

    /** I-2 — explicit batch picks bypass FEFO and need a reason. */
    public function test_manual_batch_pick_requires_reason(): void
    {
        $user = $this->makeUser();
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        $batch = $this->stock($user, $drug, 10);
        $rxItem = $this->signedRx($user, $drug, 4);
        $svc = app(DispensingService::class);

        try {
            $svc->dispensePrescription($rxItem->prescription,
                [['rx_item_id' => $rxItem->id, 'quantity' => 4,
                    'batches' => [['batch_id' => $batch->id, 'quantity' => 4]]]],
                [], $user);
            $this->fail('Manual pick without reason must be rejected');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('pick_reason', $e->errors());
        }

        $disp = $svc->dispensePrescription($rxItem->prescription->fresh(),
            [['rx_item_id' => $rxItem->id, 'quantity' => 4,
                'batches' => [['batch_id' => $batch->id, 'quantity' => 4]],
                'pick_reason' => 'Patient-requested batch']],
            [], $user);

        $this->assertSame($batch->id, $disp->items->first()->batchPicks->first()->pharmacy_batch_id);
        $this->assertSame('Patient-requested batch', $disp->items->first()->pick_reason);
    }

    /** B8.5 — restock reasons re-shelf into the pick batch; others
     *  write the stock off. Return ≤ dispensed − already returned. */
    public function test_returns_restock_or_writeoff_by_reason(): void
    {
        $user = $this->makeUser();
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        $batch = $this->stock($user, $drug, 10);
        $rxItem = $this->signedRx($user, $drug, 6);
        $svc = app(DispensingService::class);

        $restock = StockReturnReason::create(['code' => 'SEALED', 'name' => 'Unused & sealed', 'restock' => true, 'active' => true]);
        $writeoff = StockReturnReason::create(['code' => 'DMG', 'name' => 'Damaged', 'restock' => false, 'active' => true]);

        $disp = $svc->dispensePrescription($rxItem->prescription,
            [['rx_item_id' => $rxItem->id, 'quantity' => 6]], [], $user);
        $item = $disp->items->first();

        // Restock 2 → +2 back on the batch.
        $svc->returnFromPatient($item, 2, $restock->id, $user);
        $this->assertSame(2.0, (float) $item->fresh()->returned_qty);
        $this->assertSame(6.0, (float) PharmacyStockMovement::where('pharmacy_batch_id', $batch->id)->sum('quantity')); // 10 − 6 + 2

        // Write-off 1 → return_writeoff negative ledger row, not on-hand.
        $svc->returnFromPatient($item->fresh(), 1, $writeoff->id, $user);
        $this->assertSame(-1.0, (float) PharmacyStockMovement::where('type', 'return_writeoff')->sum('quantity'));
        $this->assertSame(5.0, (float) PharmacyStockMovement::where('pharmacy_batch_id', $batch->id)->sum('quantity'));

        // Over-return rejected (6 issued, 3 already returned).
        $this->expectException(ValidationException::class);
        $svc->returnFromPatient($item->fresh(), 4, $restock->id, $user);
    }

    /** Voiding a dispensation counter-moves stock, rolls the Rx line
     *  back to issuable and cancels the invoice — reason mandatory. */
    public function test_cancel_dispensation_restores_stock_and_rx(): void
    {
        $user = $this->makeUser();
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        $batch = $this->stock($user, $drug, 10);
        $rxItem = $this->signedRx($user, $drug, 5);
        $svc = app(DispensingService::class);

        $disp = $svc->dispensePrescription($rxItem->prescription,
            [['rx_item_id' => $rxItem->id, 'quantity' => 5]], [], $user);
        $this->assertSame('dispensed', $rxItem->prescription->fresh()->status);

        // No reason → rejected.
        try {
            $svc->cancel($disp, '', $user);
            $this->fail('Cancel without reason must be rejected');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reason', $e->errors());
        }

        $svc->cancel($disp->fresh(), 'Patient refused at window', $user);

        $disp->refresh();
        $this->assertSame('cancelled', $disp->status);
        $this->assertSame(0.0, (float) $rxItem->fresh()->dispensed_qty);
        $this->assertSame('signed', $rxItem->prescription->fresh()->status); // back on the queue
        $this->assertSame(10.0, (float) PharmacyStockMovement::where('pharmacy_batch_id', $batch->id)->sum('quantity'));

        // The Rx bill is untouched — the rolled-back remainder still
        // belongs to the paying patient (unpriced here → settled at 0).
        $this->assertNull($disp->invoice()->first());
        $this->assertSame('paid', $rxItem->prescription->invoice()->first()->status);
    }

    /** M-6/Z-4 — the creator cannot approve their own price row. */
    public function test_price_approval_enforces_separation_of_duty(): void
    {
        $user = $this->makeUser();
        $other = $this->colleague($user);
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        TenantContext::set($user->company_id, $user->branch_id);

        $price = DrugPrice::create([
            'drug_id' => $drug->id, 'price' => 10,
            'effective_from' => now()->toDateString(), 'status' => 'pending',
        ]);
        $price->created_by = $user->id;
        $price->save();

        $this->grant($user, ['A8.24' => ['view', 'create', 'approve', 'void']]);
        $this->grant($other, ['A8.24' => ['view', 'approve']]);

        // Creator hits the SoD wall + denied audit.
        $this->actingAs($user)->post("/pharmacy/prices/{$price->id}/approve")
            ->assertSessionHas('error');
        $this->assertTrue(AuditEntry::where('action', 'denied')->where('page_key', 'A8.24')->exists());
        $this->assertSame('pending', $price->fresh()->status);

        // The colleague approves — row becomes chargeable.
        $this->actingAs($other)->post("/pharmacy/prices/{$price->id}/approve")
            ->assertSessionHas('success');
        $this->assertSame('approved', $price->fresh()->status);
        $this->assertSame($other->id, $price->fresh()->approved_by);
    }

    /** B8.3 — bill → collect → hand over. The sale posts a PENDING
     *  dispensation with NO stock moved; the unpaid bill blocks the
     *  handover until the cashier settles it at B9.3 Payments. */
    public function test_counter_sale_bills_then_dispenses_after_payment(): void
    {
        $user = $this->makeUser();
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        $batch = $this->stock($user, $drug, 10);
        $store = $batch->store;
        DrugPrice::create([
            'drug_id' => $drug->id, 'price' => 100,
            'effective_from' => now()->subDay()->toDateString(),
            'status' => 'approved', 'approved_by' => $user->id, 'approved_at' => now(),
        ]);

        $svc = app(DispensingService::class);
        $lines = [['drug_id' => $drug->id, 'quantity' => 2]];

        // Phase 1 — the sale bills; nothing leaves the shelf.
        $disp = $svc->counterSale($store, $lines, null,
            ['first_name' => 'Walk-in', 'last_name' => 'Buyer'], [], $user);
        $this->assertSame('pending', $disp->status);
        $this->assertSame('Walk-in Buyer', $disp->buyer_name); // composed display string
        $this->assertSame(0, $disp->items()->sole()->batchPicks()->count());
        $invoice = $disp->invoice()->first();
        $this->assertSame('unpaid', $invoice->status);
        $this->assertSame(200.0, (float) $invoice->total);
        $this->assertSame(10.0, (float) PharmacyStockMovement::where('drug_id', $drug->id)->sum('quantity'));

        // The unpaid bill holds the handover — stock stays put.
        try {
            $svc->dispenseSale($disp->fresh(), [], $user);
            $this->fail('An unpaid sale must hold the handover');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payment', $e->errors());
        }
        $this->assertSame(10.0, (float) PharmacyStockMovement::where('drug_id', $drug->id)->sum('quantity'));
        $this->assertSame('pending', $disp->fresh()->status);

        // Cashier collects at B9.3 → the handover runs, stock moves.
        $this->openShift($user);
        app(\App\Services\ChargeService::class)->recordPayment($invoice->fresh(), 200, 'cash', $user);
        $done = $svc->dispenseSale($disp->fresh(), [], $user);
        $this->assertSame('completed', $done->status);
        $this->assertSame(8.0, (float) PharmacyStockMovement::where('drug_id', $drug->id)->sum('quantity'));
        $this->assertSame(2.0, (float) $done->items->first()->batchPicks->sum('quantity'));
    }

    /** S-19 — every verb is branch-scoped: a foreign Rx 404s at the
     *  binding layer and the queue only lists this branch's signed Rxs. */
    public function test_pages_and_dispense_are_branch_scoped(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B8.1' => ['view'], 'B8.2' => ['view', 'create'], 'B8.6' => ['view']]);

        $foreign = $this->makeUser(); // different company+branch
        $drug = Drug::factory()->create(['company_id' => $foreign->company_id, 'active' => true]);
        $this->stock($foreign, $drug, 10);
        $foreignItem = $this->signedRx($foreign, $drug, 5);

        TenantContext::set($user->company_id, $user->branch_id);

        // Foreign Rx → 404 on the desk.
        $this->actingAs($user)
            ->get("/pharmacy/prescriptions/{$foreignItem->prescription_id}")
            ->assertNotFound();

        // Queue shows only own branch — the foreign Rx is absent.
        $this->actingAs($user)->get('/pharmacy')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('rows', []));

        // No permission → 403 + denied audit.
        $noperms = $this->colleague($user);
        $this->actingAs($noperms)->get('/pharmacy')->assertForbidden();
    }

    /** B8.5↔B9 — a return posts a negative invoice line at the charged
     *  price so the bill drops with the goods. */
    public function test_return_posts_credit_line_on_invoice(): void
    {
        $user = $this->makeUser();
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        $this->stock($user, $drug, 10);
        $rxItem = $this->signedRx($user, $drug, 4);
        DrugPrice::create([
            'drug_id' => $drug->id, 'price' => 50,
            'effective_from' => now()->subDay()->toDateString(),
            'status' => 'approved', 'approved_by' => $user->id, 'approved_at' => now(),
        ]);
        $restock = StockReturnReason::create(['code' => 'SEALED', 'name' => 'Unused & sealed', 'restock' => true, 'active' => true]);

        $this->settleRxBill($rxItem->prescription, $user);
        $disp = app(DispensingService::class)->dispensePrescription($rxItem->prescription,
            [['rx_item_id' => $rxItem->id, 'quantity' => 4]], [], $user);
        $invoice = $rxItem->prescription->invoice()->first();
        $this->assertSame(200.0, (float) $invoice->total);

        app(DispensingService::class)->returnFromPatient($disp->items->first(), 1, $restock->id, $user);

        // The credit lands on the Rx bill — already paid, so the
        // invoice stays 'paid' and over-paid (refund path is B9.7).
        $invoice = $invoice->fresh();
        $this->assertSame(150.0, (float) $invoice->total);
        $this->assertSame('paid', $invoice->status);
        $credit = $invoice->items()->where('total', '<', 0)->firstOrFail();
        $this->assertSame(-50.0, (float) $credit->total);
        $this->assertSame(-1.0, (float) $credit->quantity);
    }

    /** A fully unpriced counter-sale invoice self-settles at bill
     *  time — dispensable immediately; nothing ever sat on the
     *  cashier's desk. */
    public function test_zero_total_counter_sale_is_immediately_dispensable(): void
    {
        $user = $this->makeUser();
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        $batch = $this->stock($user, $drug, 10);
        $svc = app(DispensingService::class);

        $disp = $svc->counterSale($batch->store,
            [['drug_id' => $drug->id, 'quantity' => 2]], null,
            ['first_name' => 'Walk-in', 'last_name' => 'Buyer'], [], $user);

        $invoice = $disp->invoice()->first();
        $this->assertSame(0.0, (float) $invoice->total);
        $this->assertSame('paid', $invoice->status);
        $this->assertSame(0, $invoice->payments()->count());

        // Bill settled on arrival → the handover runs straight through.
        $done = $svc->dispenseSale($disp->fresh(), [], $user);
        $this->assertSame('completed', $done->status);
        $this->assertSame(8.0, (float) PharmacyStockMovement::where('drug_id', $drug->id)->sum('quantity'));
    }

    /** I-2 — same batch number means same expiry; a contradicting
     *  re-receipt is rejected, not merged. */
    public function test_receipt_rejects_conflicting_expiry_on_existing_batch(): void
    {
        $user = $this->makeUser();
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        $batch = $this->stock($user, $drug, 10); // expires now()+1y
        $store = $batch->store;
        $svc = app(PharmacyStockService::class);

        // Same expiry → merges fine.
        $svc->receive($store, $drug, [
            'quantity' => 5, 'batch_no' => 'B1',
            'expires_at' => now()->addYear()->toDateString(),
        ], $user);
        $this->assertSame(15.0, $batch->fresh()->balance());

        // Different expiry → rejected.
        $this->expectException(ValidationException::class);
        $svc->receive($store, $drug, [
            'quantity' => 5, 'batch_no' => 'B1',
            'expires_at' => now()->addMonths(3)->toDateString(),
        ], $user);
    }

    // ---------- B8.2↔B9 — pay-before-dispense gate ----------

    /** The meds bill is raised at signing: priced lines, snapshot
     *  prices, prescription_item lineage on every row. */
    public function test_signing_posts_the_meds_bill(): void
    {
        $user = $this->makeUser();
        TenantContext::set($user->company_id, $user->branch_id);
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        DrugPrice::create([
            'drug_id' => $drug->id, 'price' => 50,
            'effective_from' => now()->subDay()->toDateString(),
            'status' => 'approved', 'approved_by' => $user->id, 'approved_at' => now(),
        ]);

        $patient = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        $visit = \App\Models\Visit::factory()->create([
            'patient_id' => $patient->id,
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        $encounter = Encounter::factory()->create([
            'visit_id' => $visit->id,
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        $rx = Prescription::factory()->create([
            'encounter_id' => $encounter->id, 'prescriber_id' => $user->id,
            'status' => 'draft',
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        PrescriptionItem::factory()->create([
            'prescription_id' => $rx->id, 'drug_id' => $drug->id,
            'quantity' => 3, 'dispensed_qty' => 0,
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);

        app(\App\Services\PrescriptionService::class)->sign($rx, $user);

        $bill = Invoice::where('source_type', 'prescription')
            ->where('source_id', $rx->id)->sole();
        $this->assertSame('unpaid', $bill->status);
        $this->assertSame(150.0, (float) $bill->total);
        $this->assertSame($patient->id, $bill->patient_id);
        $line = $bill->items()->sole();
        $this->assertSame('prescription_item', $line->source_type);
        $this->assertSame(50.0, (float) $line->unit_price);
    }

    /** An unpaid meds bill holds the dispense — nothing moves. */
    public function test_unpaid_meds_bill_blocks_dispensing(): void
    {
        $user = $this->makeUser();
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        $this->stock($user, $drug, 10);
        $rxItem = $this->signedRx($user, $drug, 4);
        DrugPrice::create([
            'drug_id' => $drug->id, 'price' => 50,
            'effective_from' => now()->subDay()->toDateString(),
            'status' => 'approved', 'approved_by' => $user->id, 'approved_at' => now(),
        ]);
        app(\App\Services\ChargeService::class)->billPrescription($rxItem->prescription, $user);

        try {
            app(DispensingService::class)->dispensePrescription($rxItem->prescription,
                [['rx_item_id' => $rxItem->id, 'quantity' => 4]], [], $user);
            $this->fail('An unpaid meds bill must hold the dispense');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payment', $e->errors());
        }

        $this->assertSame(10.0, (float) PharmacyStockMovement::where('drug_id', $drug->id)->sum('quantity'));
        $this->assertSame(0, Dispensation::count());
        $this->assertSame('signed', $rxItem->prescription->fresh()->status);
    }

    /** Part-paid is still a debt — the shelf stays closed. */
    public function test_part_paid_bill_blocks_dispensing(): void
    {
        $user = $this->makeUser();
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        $this->stock($user, $drug, 10);
        $rxItem = $this->signedRx($user, $drug, 4);
        DrugPrice::create([
            'drug_id' => $drug->id, 'price' => 50,
            'effective_from' => now()->subDay()->toDateString(),
            'status' => 'approved', 'approved_by' => $user->id, 'approved_at' => now(),
        ]);
        $bill = app(\App\Services\ChargeService::class)->billPrescription($rxItem->prescription, $user);
        $this->openShift($user);
        app(\App\Services\ChargeService::class)->recordPayment($bill->fresh(), 100, 'cash', $user);
        $this->assertSame('part_paid', $bill->fresh()->status);

        try {
            app(DispensingService::class)->dispensePrescription($rxItem->prescription,
                [['rx_item_id' => $rxItem->id, 'quantity' => 4]], [], $user);
            $this->fail('A part-paid bill must still hold the dispense');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payment', $e->errors());
        }
    }

    /** Sponsor-papered bills aren't the patient's to pay — the claim
     *  settles them, so dispensing proceeds. */
    public function test_sponsor_papered_bill_dispenses(): void
    {
        $user = $this->makeUser();
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        $this->stock($user, $drug, 10);
        $rxItem = $this->signedRx($user, $drug, 2);
        DrugPrice::create([
            'drug_id' => $drug->id, 'price' => 100,
            'effective_from' => now()->subDay()->toDateString(),
            'status' => 'approved', 'approved_by' => $user->id, 'approved_at' => now(),
        ]);
        $bill = app(\App\Services\ChargeService::class)->billPrescription($rxItem->prescription, $user);

        $sponsor = \App\Models\Sponsor::create([
            'code' => 'NHIF'.fake()->unique()->numberBetween(10, 99),
            'name' => 'National Insurer', 'sponsor_type' => 'insurer', 'active' => true,
        ]);
        $link = \App\Models\PatientSponsor::create([
            'patient_id' => $bill->patient_id, 'sponsor_id' => $sponsor->id,
            'member_no' => 'MBR-1', 'is_primary' => true,
        ]);
        app(\App\Services\ChargeService::class)->assignPayer($bill, 'sponsor', $link, $user);

        $disp = app(DispensingService::class)->dispensePrescription($rxItem->prescription,
            [['rx_item_id' => $rxItem->id, 'quantity' => 2]], [], $user);
        $this->assertSame('completed', $disp->status);
        $this->assertSame(2.0, (float) $rxItem->fresh()->dispensed_qty);
    }

    /** A legacy signed Rx with no bill: the first dispense attempt
     *  raises the bill, refuses — and the bill survives for the
     *  cashier so the retry works after payment. */
    public function test_unbilled_rx_leaves_a_payable_bill_behind(): void
    {
        $user = $this->makeUser();
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        $this->stock($user, $drug, 10);
        $rxItem = $this->signedRx($user, $drug, 4);
        DrugPrice::create([
            'drug_id' => $drug->id, 'price' => 50,
            'effective_from' => now()->subDay()->toDateString(),
            'status' => 'approved', 'approved_by' => $user->id, 'approved_at' => now(),
        ]);
        $svc = app(DispensingService::class);

        try {
            $svc->dispensePrescription($rxItem->prescription,
                [['rx_item_id' => $rxItem->id, 'quantity' => 4]], [], $user);
            $this->fail('The raised bill must hold the dispense');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payment', $e->errors());
        }

        $bill = Invoice::where('source_type', 'prescription')
            ->where('source_id', $rxItem->prescription_id)->sole();
        $this->assertSame('unpaid', $bill->status);
        $this->assertSame(200.0, (float) $bill->total);
        $this->assertSame(0, Dispensation::count());

        // Cashier settles it — the retry dispenses.
        $this->openShift($user);
        app(\App\Services\ChargeService::class)->recordPayment($bill, 200, 'cash', $user);
        $disp = $svc->dispensePrescription($rxItem->prescription->fresh(),
            [['rx_item_id' => $rxItem->id, 'quantity' => 4]], [], $user);
        $this->assertSame('completed', $disp->status);
    }

    /** B8.4↔B9 — a substitution bills the delta on the Rx invoice:
     *  substitute debited at the dispense price, the replaced
     *  prescribed quantity credited at the billed price. */
    public function test_substitution_bills_the_delta_on_the_rx_invoice(): void
    {
        $user = $this->makeUser();
        $prescribed = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        $substitute = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        $this->stock($user, $substitute, 10);
        $rxItem = $this->signedRx($user, $prescribed, 3);
        foreach ([[$prescribed, 20], [$substitute, 30]] as [$d, $p]) {
            DrugPrice::create([
                'drug_id' => $d->id, 'price' => $p,
                'effective_from' => now()->subDay()->toDateString(),
                'status' => 'approved', 'approved_by' => $user->id, 'approved_at' => now(),
            ]);
        }
        $bill = $this->settleRxBill($rxItem->prescription, $user); // 3 × 20 = 60 paid

        app(DispensingService::class)->dispensePrescription($rxItem->prescription,
            [['rx_item_id' => $rxItem->id, 'quantity' => 3,
                'substitute_drug_id' => $substitute->id, 'substitution_reason' => 'Stock out']],
            [], $user);

        $bill = $bill->fresh();
        // Debit 3 × 30 = 90, credit 3 × 20 = 60 → residual 30 owed.
        $this->assertSame(90.0, (float) $bill->total);
        $this->assertSame(60.0, (float) $bill->paid_total);
        $this->assertSame('part_paid', $bill->status);
        $this->assertSame(90.0, (float) $bill->items()
            ->where('source_type', 'dispensation_item')->value('total'));
        $this->assertSame(-60.0, (float) $bill->items()
            ->where('source_type', 'prescription_item')->where('total', '<', 0)->value('total'));
    }

    /** Voiding an Rx dispense unwinds the substitution delta — the
     *  patient keeps their paid-for prescribed remainder. */
    public function test_cancel_dispense_reverses_the_substitution_delta(): void
    {
        $user = $this->makeUser();
        $prescribed = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        $substitute = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        $this->stock($user, $substitute, 10);
        $rxItem = $this->signedRx($user, $prescribed, 3);
        foreach ([[$prescribed, 20], [$substitute, 30]] as [$d, $p]) {
            DrugPrice::create([
                'drug_id' => $d->id, 'price' => $p,
                'effective_from' => now()->subDay()->toDateString(),
                'status' => 'approved', 'approved_by' => $user->id, 'approved_at' => now(),
            ]);
        }
        $bill = $this->settleRxBill($rxItem->prescription, $user);
        $svc = app(DispensingService::class);

        $disp = $svc->dispensePrescription($rxItem->prescription,
            [['rx_item_id' => $rxItem->id, 'quantity' => 3,
                'substitute_drug_id' => $substitute->id, 'substitution_reason' => 'Stock out']],
            [], $user);
        $this->assertSame(90.0, (float) $bill->fresh()->total);

        $svc->cancel($disp->fresh(), 'Patient refused at window', $user);

        // Delta unwound: bill is back to the signed 60 — fully paid.
        $bill = $bill->fresh();
        $this->assertSame(60.0, (float) $bill->total);
        $this->assertSame('paid', $bill->status);
        $this->assertSame('signed', $rxItem->prescription->fresh()->status);
    }

    /** Cancelling the Rx voids an untouched bill; a paid bill rides
     *  to the refund path instead. */
    public function test_cancelling_the_rx_voids_an_untouched_bill(): void
    {
        $user = $this->makeUser();
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        $rxItem = $this->signedRx($user, $drug, 4);
        DrugPrice::create([
            'drug_id' => $drug->id, 'price' => 50,
            'effective_from' => now()->subDay()->toDateString(),
            'status' => 'approved', 'approved_by' => $user->id, 'approved_at' => now(),
        ]);
        $bill = app(\App\Services\ChargeService::class)->billPrescription($rxItem->prescription, $user);

        app(\App\Services\PrescriptionService::class)->cancel($rxItem->prescription, $user, 'Duplicate Rx');

        $this->assertSame('cancelled', $bill->fresh()->status);
        $this->assertSame('cancelled', $rxItem->prescription->fresh()->status);
    }

    /** Approving a category-specific price must not supersede the
     *  generic fallback other categories resolve against. */
    public function test_category_price_approval_keeps_generic_fallback(): void
    {
        $user = $this->makeUser();
        $other = $this->colleague($user);
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        TenantContext::set($user->company_id, $user->branch_id);
        $category = \App\Models\PatientCategory::create([
            'company_id' => $user->company_id, 'code' => 'VIPC', 'name' => 'VIP',
            'payer_type' => 'self', 'active' => true,
        ]);

        $generic = DrugPrice::create([
            'drug_id' => $drug->id, 'price' => 100,
            'effective_from' => now()->subDay()->toDateString(), 'status' => 'approved',
            'approved_by' => $other->id, 'approved_at' => now(),
        ]);
        $catPrice = DrugPrice::create([
            'drug_id' => $drug->id, 'patient_category_id' => $category->id, 'price' => 250,
            'effective_from' => now()->toDateString(), 'status' => 'pending',
            'created_by' => $user->id,
        ]);

        $this->grant($other, ['A8.24' => ['view', 'approve']]);
        $this->actingAs($other)->post("/pharmacy/prices/{$catPrice->id}/approve")
            ->assertSessionHas('success');

        // Category row approved; the generic fallback SURVIVES.
        $this->assertSame('approved', $catPrice->fresh()->status);
        $this->assertSame('approved', $generic->fresh()->status);
        $this->assertSame(250.0, (float) DrugPrice::resolve($drug->id, $category->id)->price);
        $this->assertSame(100.0, (float) DrugPrice::resolve($drug->id, null)->price);
    }

    /** Z-4 — the approver stamp must be a DIFFERENT user who is also
     *  active and in the actor's company. */
    public function test_adjustment_approver_must_be_active_same_company(): void
    {
        $user = $this->makeUser();
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        $batch = $this->stock($user, $drug, 10);
        $store = $batch->store;
        $svc = app(PharmacyStockService::class);

        $reason = StockAdjustmentReason::create([
            'code' => 'COUNT-SHORT', 'name' => 'Stock take shortage',
            'requires_approval' => true, 'active' => true,
        ]);
        $suspended = $this->colleague($user);
        $suspended->forceFill(['status' => User::STATUS_SUSPENDED])->save();
        $foreigner = $this->makeUser(); // other company

        // Suspended colleague can't approve.
        try {
            $svc->move($store, $drug, 'adjustment', 1, [
                'pharmacy_batch_id' => $batch->id,
                'adjustment_reason_id' => $reason->id, 'approver_id' => $suspended->id,
            ], $user);
            $this->fail('Suspended approver must be rejected');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('approver_id', $e->errors());
        }

        // Cross-company approver can't approve either.
        try {
            $svc->move($store, $drug, 'adjustment', 1, [
                'pharmacy_batch_id' => $batch->id,
                'adjustment_reason_id' => $reason->id, 'approver_id' => $foreigner->id,
            ], $user);
            $this->fail('Cross-company approver must be rejected');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('approver_id', $e->errors());
        }

        // Active same-company colleague → posts.
        $approver = $this->colleague($user);
        $svc->move($store, $drug, 'adjustment', 1, [
            'pharmacy_batch_id' => $batch->id,
            'adjustment_reason_id' => $reason->id, 'approver_id' => $approver->id,
        ], $user);
        $mov = PharmacyStockMovement::where('drug_id', $drug->id)->where('type', 'adjustment')->firstOrFail();
        $this->assertSame($approver->id, $mov->approved_by);
    }

    /** The completed-dispensations lane takes an optional from/to
     *  window on the dispense timestamp — unset shows the latest 50. */
    public function test_queue_recent_lane_honours_a_date_range(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B8.1' => ['view']]);

        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        $this->stock($user, $drug, 20);
        $rxItem = $this->signedRx($user, $drug, 5);
        $disp = app(DispensingService::class)->dispensePrescription($rxItem->prescription,
            [['rx_item_id' => $rxItem->id, 'quantity' => 5]], [], $user);
        $disp->created_at = now()->subDays(6);
        $disp->save();

        $from = now()->subDays(7)->toDateString();
        $to = now()->subDays(5)->toDateString();

        $this->actingAs($user)->get('/pharmacy')
            ->assertInertia(fn ($p) => $p->has('recent', 1));
        $this->actingAs($user)->get('/pharmacy?from='.now()->toDateString())
            ->assertInertia(fn ($p) => $p->has('recent', 0));
        $this->actingAs($user)->get("/pharmacy?from={$from}&to={$to}")
            ->assertInertia(fn ($p) => $p->has('recent', 1)->where('filters.from', $from));
    }
}
