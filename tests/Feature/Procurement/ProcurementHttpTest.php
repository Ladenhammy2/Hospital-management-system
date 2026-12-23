<?php

namespace Tests\Feature\Procurement;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Drug;
use App\Models\GrnItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B10.1–B10.4 HTTP surface — per-verb permission middleware, branch
 *  404s via tenant-scoped binding, store resolution, and the full
 *  requisition → order → GRN → invoice lifecycle over the wire. */
class ProcurementHttpTest extends TestCase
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

    protected function grant(User $user, array $grants, ?float $limit = null): Role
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
                ['role_id' => $role->id, 'page_key' => $pageKey, 'limit_value' => $limit],
                collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                    ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
            ));
        }

        $user->forceFill(['primary_role_id' => $role->id])->save();

        return $role;
    }

    protected function store(User $user): Store
    {
        $store = Store::factory()->create([
            'store_type' => 'pharmacy', 'active' => true, 'allow_negative' => false,
        ]);
        $store->forceFill(['company_id' => $user->company_id])->save();
        $store->assignedUsers()->syncWithoutDetaching([$user->id]);

        return $store;
    }

    protected function supplier(User $user): Supplier
    {
        $supplier = new Supplier;
        $supplier->forceFill([
            'company_id' => $user->company_id,
            'code' => 'SUP'.fake()->unique()->numberBetween(100, 999),
            'name' => 'Acme Meds '.fake()->unique()->numberBetween(100, 999),
            'active' => true,
        ]);
        $supplier->save();

        return $supplier;
    }

    protected function drug(User $user): Drug
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
    }

    // ---------------- capability gates ----------------

    /** Each verb family demands its own B10.x capability. */
    public function test_routes_require_their_capabilities(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->get('/procurement/requisitions')->assertForbidden();
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B10.1']);
        $this->actingAs($user)->get('/procurement/orders')->assertForbidden();
        $this->actingAs($user)->get('/procurement/invoices')->assertForbidden();
    }

    /** View ≠ create: a view-only user reads but can't write. */
    public function test_view_only_cannot_write(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B10.1' => ['view']]);
        $this->store($user);
        $drug = $this->drug($user);

        $this->actingAs($user)->get('/procurement/requisitions')->assertOk();
        $this->actingAs($user)->post('/procurement/requisitions', [
            'lines' => [['drug_id' => $drug->id, 'quantity' => 5]],
        ])->assertForbidden();
    }

    /** The manual requisition demands an intended supplier — the form
     *  field is required, and a missing one bounces with a form error. */
    public function test_requisition_requires_supplier(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B10.1' => ['view', 'create']]);
        $this->store($user);
        $drug = $this->drug($user);
        $supplier = $this->supplier($user);

        // Missing → validation error, nothing created.
        $this->actingAs($user)->post('/procurement/requisitions', [
            'lines' => [['drug_id' => $drug->id, 'quantity' => 5]],
        ])->assertSessionHasErrors('supplier_id');
        $this->assertSame(0, PurchaseRequisition::count());

        // Present → lands on the row.
        $this->actingAs($user)->post('/procurement/requisitions', [
            'supplier_id' => $supplier->id,
            'lines' => [['drug_id' => $drug->id, 'quantity' => 5]],
        ])->assertRedirect();
        $this->assertSame($supplier->id, PurchaseRequisition::sole()->supplier_id);
    }

    // ---------------- lifecycle over HTTP ----------------

    /** The full chain end-to-end over HTTP: PRQ → approve → PO →
     *  approve → send → GRN → SINV match. */
    public function test_full_chain_over_http(): void
    {
        $buyer = $this->makeUser();
        $approver = $this->colleague($buyer);
        $this->grant($buyer, ['B10.1' => ['view', 'create', 'approve'], 'B10.2' => ['view', 'create', 'edit'],
            'B10.3' => ['view', 'create'], 'B10.4' => ['view', 'create']]);
        $this->grant($approver, ['B10.1' => ['approve'], 'B10.2' => ['approve'], 'B10.4' => ['approve']]);
        $store = $this->store($buyer);
        $store->assignedUsers()->syncWithoutDetaching([$approver->id]);
        $supplier = $this->supplier($buyer);
        $drug = $this->drug($buyer);
        TenantContext::set($buyer->company_id, $buyer->branch_id);

        // 1. requisition — create + submit (supplier mandatory).
        $this->actingAs($buyer)->post('/procurement/requisitions', [
            'store_id' => $store->id,
            'supplier_id' => $supplier->id,
            'submit' => true,
            'lines' => [['drug_id' => $drug->id, 'quantity' => 10]],
        ])->assertRedirect();
        $req = PurchaseRequisition::sole();
        $this->assertSame('submitted', $req->status);

        // 2. approve — buyer can't (Z-4), approver can.
        $this->actingAs($buyer)->post("/procurement/requisitions/{$req->id}/approve")
            ->assertSessionHasErrors('approval');
        $this->actingAs($approver)->post("/procurement/requisitions/{$req->id}/approve")->assertRedirect();
        $this->assertSame('approved', $req->fresh()->status);

        // 3. PO from the requisition, submitted at once.
        $this->actingAs($buyer)->post('/procurement/orders', [
            'store_id' => $store->id,
            'supplier_id' => $supplier->id,
            'purchase_requisition_id' => $req->id,
            'submit' => true,
            'lines' => [['drug_id' => $drug->id, 'quantity' => 10, 'unit_price' => 5]],
        ])->assertRedirect();
        $po = PurchaseOrder::sole();
        $this->assertSame('pending_approval', $po->status);
        $this->assertSame('converted', $req->fresh()->status);

        // 4. approve (different user, no limit = unlimited) + send.
        $this->actingAs($approver)->post("/procurement/orders/{$po->id}/approve")->assertRedirect();
        $this->actingAs($buyer)->post("/procurement/orders/{$po->id}/send")->assertRedirect();
        $this->assertSame('sent', $po->fresh()->status);

        // 5. GRN — post the open line.
        $poItem = $po->items()->first();
        $this->actingAs($buyer)->post("/procurement/orders/{$po->id}/receive", [
            'lines' => [[
                'po_item_id' => $poItem->id, 'qty_received' => 10,
                'batch_no' => 'B-77', 'expires_at' => '2028-01-01',
            ]],
        ])->assertRedirect();
        $this->assertSame('received', $po->fresh()->status);
        $this->assertNotNull(GrnItem::sole()->pharmacy_stock_movement_id);

        // 6. supplier invoice — exact three-way match.
        $this->actingAs($buyer)->post('/procurement/invoices', [
            'supplier_id' => $supplier->id,
            'purchase_order_id' => $po->id,
            'invoice_no' => 'SUP-HTTP-1',
            'invoice_date' => '2027-01-20',
            'items' => [[
                'purchase_order_item_id' => $poItem->id, 'drug_id' => $drug->id,
                'quantity' => 10, 'unit_price' => 5,
            ]],
        ])->assertRedirect();
        $inv = SupplierInvoice::sole();
        $this->assertSame('matched', $inv->status);
    }

    /** Z-5 via HTTP — the approver's limit blocks the post; a
     *  ValidationException surfaces as session errors for Inertia. */
    public function test_order_approval_respects_limit_over_http(): void
    {
        $buyer = $this->makeUser();
        $approver = $this->colleague($buyer);
        $this->grant($buyer, ['B10.2' => ['create', 'edit']]);
        $this->grant($approver, ['B10.2' => ['approve']], limit: 60.0); // PO = $150
        $store = $this->store($buyer);
        $supplier = $this->supplier($buyer);
        $drug = $this->drug($buyer);
        TenantContext::set($buyer->company_id, $buyer->branch_id);

        $this->actingAs($buyer)->post('/procurement/orders', [
            'store_id' => $store->id,
            'supplier_id' => $supplier->id,
            'submit' => true,
            'lines' => [['drug_id' => $drug->id, 'quantity' => 30, 'unit_price' => 5]],
        ]);

        $po = PurchaseOrder::sole();
        $this->actingAs($approver)->post("/procurement/orders/{$po->id}/approve")
            ->assertSessionHasErrors('order');
        $this->assertSame('pending_approval', $po->fresh()->status);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied', 'page_key' => 'B10.2', 'user_id' => $approver->id,
        ]);
    }

    // ---------------- tenancy + store resolution ----------------

    /** S-19 — a PO from another branch 404s at route binding. */
    public function test_cross_branch_order_404s(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B10.2' => ['view']]);
        $this->store($user);

        $otherCo = Company::create(['code' => 'OTHER', 'name' => 'Other Co', 'is_active' => true]);
        $otherBranch = Branch::factory()->create(['company_id' => $otherCo->id]);
        TenantContext::set($otherCo->id, $otherBranch->id);
        $foreignStore = Store::factory()->create();
        $foreignStore->forceFill(['company_id' => $otherCo->id])->save();
        $foreignSupplier = new Supplier;
        $foreignSupplier->forceFill(['company_id' => $otherCo->id, 'code' => 'F1', 'name' => 'Foreign Co', 'active' => true]);
        $foreignSupplier->save();
        $foreign = PurchaseOrder::create([
            'store_id' => $foreignStore->id, 'po_number' => 'PO-FOR-1',
            'supplier_id' => $foreignSupplier->id, 'status' => 'draft', 'total' => 10,
        ]);

        // Route binding resolves BEFORE ResolveTenantContext runs, so the
        // static context must already look like the actor's request.
        TenantContext::set($user->company_id, $user->branch_id);

        $this->actingAs($user)->get("/procurement/orders/{$foreign->id}")->assertNotFound();
    }

    /** No assigned store → the create surfaces a field error, not a 500. */
    public function test_requisition_without_store_assignment_errors_cleanly(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B10.1' => ['create']]);
        $drug = $this->drug($user); // store exists in branch but unassigned
        $supplier = $this->supplier($user);

        $this->actingAs($user)->post('/procurement/requisitions', [
            'supplier_id' => $supplier->id,
            'lines' => [['drug_id' => $drug->id, 'quantity' => 5]],
        ])->assertSessionHasErrors('store');
    }

    /** GRN posts require B10.3.create — a B10.2 view-only user 403s. */
    public function test_grn_endpoint_is_gated_separately(): void
    {
        $buyer = $this->makeUser();
        $approver = $this->colleague($buyer);
        $this->grant($buyer, ['B10.2' => ['create', 'edit', 'view']]);
        $this->grant($approver, ['B10.2' => ['approve']]);
        $store = $this->store($buyer);
        $supplier = $this->supplier($buyer);
        $drug = $this->drug($buyer);
        TenantContext::set($buyer->company_id, $buyer->branch_id);

        $this->actingAs($buyer)->post('/procurement/orders', [
            'store_id' => $store->id, 'supplier_id' => $supplier->id, 'submit' => true,
            'lines' => [['drug_id' => $drug->id, 'quantity' => 5, 'unit_price' => 5]],
        ]);
        $po = PurchaseOrder::sole();
        $this->actingAs($approver)->post("/procurement/orders/{$po->id}/approve");

        // Buyer lacks B10.3 — the receive endpoint denies them.
        $this->actingAs($buyer)->get("/procurement/orders/{$po->id}/receive")->assertForbidden();
        $this->actingAs($buyer)->post("/procurement/orders/{$po->id}/receive", [
            'lines' => [['po_item_id' => $po->items()->first()->id, 'qty_received' => 5, 'batch_no' => 'B1']],
        ])->assertForbidden();
    }

    /** The three /new form endpoints render (assignedStores must return
     *  an array — a raw Collection 500s on the return type). */
    public function test_form_pages_render(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B10.1' => ['view', 'create'], 'B10.2' => ['view', 'create'],
            'B10.4' => ['view', 'create']]);
        $this->store($user);
        TenantContext::set($user->company_id, $user->branch_id);

        $this->actingAs($user)->get('/procurement/requisitions/new')
            ->assertOk()->assertInertia(fn ($p) => $p->component('Procurement/RequisitionForm'));
        $this->actingAs($user)->get('/procurement/orders/new')
            ->assertOk()->assertInertia(fn ($p) => $p->component('Procurement/OrderForm'));
        $this->actingAs($user)->get('/procurement/invoices/new')
            ->assertOk()->assertInertia(fn ($p) => $p->component('Procurement/SupplierInvoiceForm'));
    }

    // ---------------- CRUD — edit drafts, cancel with reason ----------------

    /** Unapproved requisitions (draft|submitted) edit — the line set
     *  rewrites; approval is the point of no return. Cancel works on
     *  draft/submitted with a reason. */
    public function test_requisition_edit_and_cancel_over_http(): void
    {
        $user = $this->makeUser();
        $approver = $this->colleague($user);
        $this->grant($user, ['B10.1' => ['view', 'create', 'edit', 'void']]);
        $this->grant($approver, ['B10.1' => ['approve']]);
        $this->store($user);
        $supplier = $this->supplier($user);
        $drug = $this->drug($user);
        TenantContext::set($user->company_id, $user->branch_id);

        $this->actingAs($user)->post('/procurement/requisitions', [
            'supplier_id' => $supplier->id,
            'lines' => [['drug_id' => $drug->id, 'quantity' => 5]],
        ])->assertRedirect();
        $req = PurchaseRequisition::sole();

        $this->actingAs($user)->get("/procurement/requisitions/{$req->id}/edit")
            ->assertOk()->assertInertia(fn ($p) => $p
                ->component('Procurement/RequisitionForm')->has('requisition'));
        $this->actingAs($user)->put("/procurement/requisitions/{$req->id}", [
            'supplier_id' => $supplier->id,
            'lines' => [['drug_id' => $drug->id, 'quantity' => 9]],
        ])->assertRedirect();
        $this->assertSame(9.0, (float) $req->fresh()->items()->sole()->quantity);

        // Submitted requisitions still edit — the approval gate is the
        // cutoff, not submission.
        $this->actingAs($user)->post("/procurement/requisitions/{$req->id}/submit");
        $this->actingAs($user)->put("/procurement/requisitions/{$req->id}", [
            'supplier_id' => $supplier->id,
            'lines' => [['drug_id' => $drug->id, 'quantity' => 7]],
        ])->assertRedirect();
        $this->assertSame(7.0, (float) $req->fresh()->items()->sole()->quantity);

        // Approved → locked.
        $this->actingAs($approver)->post("/procurement/requisitions/{$req->id}/approve");
        $this->actingAs($user)->put("/procurement/requisitions/{$req->id}", [
            'supplier_id' => $supplier->id,
            'lines' => [['drug_id' => $drug->id, 'quantity' => 3]],
        ])->assertSessionHasErrors('requisition');

        // Cancel needs a reason; approved requisitions can't be
        // cancelled at all — a second doc covers the cancel path.
        $this->actingAs($user)->post("/procurement/requisitions/{$req->id}/cancel", [
            'reason' => 'Withdraw it',
        ])->assertSessionHasErrors('requisition');

        $this->actingAs($user)->post('/procurement/requisitions', [
            'supplier_id' => $supplier->id,
            'lines' => [['drug_id' => $drug->id, 'quantity' => 2]],
        ]);
        $draft = PurchaseRequisition::where('status', 'draft')->sole();
        $this->actingAs($user)->post("/procurement/requisitions/{$draft->id}/cancel")
            ->assertSessionHasErrors('reason');
        $this->actingAs($user)->post("/procurement/requisitions/{$draft->id}/cancel", [
            'reason' => 'No longer needed',
        ])->assertRedirect();
        $this->assertSame('cancelled', $draft->fresh()->status);
        $this->assertDatabaseHas('audit_entries', ['action' => 'void', 'page_key' => 'B10.1']);
    }

    /** Unapproved POs (draft|pending_approval) edit — the total
     *  re-derives; approval locks the order; the requisition's supplier
     *  lock survives editing. */
    public function test_order_edit_over_http(): void
    {
        $buyer = $this->makeUser();
        $approver = $this->colleague($buyer);
        $this->grant($buyer, ['B10.1' => ['create', 'view'], 'B10.2' => ['view', 'create', 'edit']]);
        $this->grant($approver, ['B10.1' => ['approve'], 'B10.2' => ['approve']]);
        $store = $this->store($buyer);
        $supplier = $this->supplier($buyer);
        $otherSupplier = $this->supplier($buyer);
        $drug = $this->drug($buyer);
        TenantContext::set($buyer->company_id, $buyer->branch_id);

        // Standalone draft PO — edit rewrites lines and re-derives the total.
        $this->actingAs($buyer)->post('/procurement/orders', [
            'store_id' => $store->id, 'supplier_id' => $supplier->id,
            'lines' => [['drug_id' => $drug->id, 'quantity' => 10, 'unit_price' => 5]],
        ])->assertRedirect();
        $po = PurchaseOrder::sole();

        $this->actingAs($buyer)->get("/procurement/orders/{$po->id}/edit")
            ->assertOk()->assertInertia(fn ($p) => $p
                ->component('Procurement/OrderForm')->has('order'));
        $this->actingAs($buyer)->put("/procurement/orders/{$po->id}", [
            'supplier_id' => $otherSupplier->id,
            'lines' => [['drug_id' => $drug->id, 'quantity' => 8, 'unit_price' => 7]],
        ])->assertRedirect();
        $po = $po->fresh();
        $this->assertSame(56.0, (float) $po->total);
        $this->assertSame($otherSupplier->id, $po->supplier_id);

        // Pending approval still edits — the approve step is the cutoff.
        $this->actingAs($buyer)->post("/procurement/orders/{$po->id}/submit");
        $this->actingAs($buyer)->put("/procurement/orders/{$po->id}", [
            'supplier_id' => $supplier->id,
            'lines' => [['drug_id' => $drug->id, 'quantity' => 8, 'unit_price' => 6]],
        ])->assertRedirect();
        $this->assertSame(48.0, (float) $po->fresh()->total);

        // Approved → locked.
        $this->actingAs($approver)->post("/procurement/orders/{$po->id}/approve");
        $this->actingAs($buyer)->put("/procurement/orders/{$po->id}", [
            'supplier_id' => $supplier->id,
            'lines' => [['drug_id' => $drug->id, 'quantity' => 8, 'unit_price' => 7]],
        ])->assertSessionHasErrors('order');

        // A PO converted from a supplier-named requisition can't be
        // re-vendored by editing.
        $this->actingAs($buyer)->post('/procurement/requisitions', [
            'supplier_id' => $supplier->id, 'submit' => true,
            'lines' => [['drug_id' => $drug->id, 'quantity' => 4]],
        ]);
        $req = PurchaseRequisition::sole();
        $this->actingAs($approver)->post("/procurement/requisitions/{$req->id}/approve");
        $this->actingAs($buyer)->post('/procurement/orders', [
            'store_id' => $store->id, 'supplier_id' => $supplier->id,
            'purchase_requisition_id' => $req->id,
            'lines' => [['drug_id' => $drug->id, 'quantity' => 4, 'unit_price' => 5]],
        ]);
        $po2 = PurchaseOrder::whereKeyNot($po->id)->sole();
        $this->actingAs($buyer)->put("/procurement/orders/{$po2->id}", [
            'supplier_id' => $otherSupplier->id,
            'lines' => [['drug_id' => $drug->id, 'quantity' => 4, 'unit_price' => 5]],
        ])->assertSessionHasErrors('supplier');
        $this->assertSame($supplier->id, $po2->fresh()->supplier_id);
    }

    /** Unpaid invoices edit (the match re-runs, prior sign-off clears)
     *  and cancel; a posted payment locks both. */
    public function test_invoice_edit_and_cancel_over_http(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B10.4' => ['view', 'create', 'edit', 'void']]);
        $supplier = $this->supplier($user);
        $drug = $this->drug($user);
        TenantContext::set($user->company_id, $user->branch_id);

        // Free invoice — unlinked lines → variance.
        $this->actingAs($user)->post('/procurement/invoices', [
            'supplier_id' => $supplier->id,
            'invoice_no' => 'INV-E1', 'invoice_date' => '2027-02-01',
            'items' => [['drug_id' => $drug->id, 'quantity' => 4, 'unit_price' => 10]],
        ])->assertRedirect();
        $inv = SupplierInvoice::sole();
        $this->assertSame('variance', $inv->status);

        $this->actingAs($user)->get("/procurement/invoices/{$inv->id}/edit")
            ->assertOk()->assertInertia(fn ($p) => $p
                ->component('Procurement/SupplierInvoiceForm')->has('invoice'));
        $this->actingAs($user)->put("/procurement/invoices/{$inv->id}", [
            'supplier_id' => $supplier->id,
            'invoice_no' => 'INV-E2', 'invoice_date' => '2027-02-02',
            'items' => [['drug_id' => $drug->id, 'quantity' => 6, 'unit_price' => 10]],
        ])->assertRedirect();
        $inv = $inv->fresh();
        $this->assertSame('INV-E2', $inv->invoice_no);
        $this->assertSame(60.0, (float) $inv->total);

        // A posted payment locks the invoice — reverse it first.
        $inv->forceFill(['status' => 'matched'])->save();
        $payment = \App\Models\SupplierPayment::create([
            'supplier_invoice_id' => $inv->id, 'payment_number' => 'SPAY-T1',
            'amount' => 10, 'method' => 'cash', 'status' => 'posted',
            'paid_at' => now(), 'paid_by' => $user->id, 'created_by' => $user->id,
        ]);
        $this->actingAs($user)->put("/procurement/invoices/{$inv->id}", [
            'supplier_id' => $supplier->id,
            'invoice_no' => 'INV-E3', 'invoice_date' => '2027-02-02',
            'items' => [['drug_id' => $drug->id, 'quantity' => 6, 'unit_price' => 10]],
        ])->assertSessionHasErrors('invoice');
        $this->actingAs($user)->post("/procurement/invoices/{$inv->id}/cancel", [
            'reason' => 'Wrong bill',
        ])->assertSessionHasErrors('invoice');

        $payment->forceFill(['status' => 'reversed'])->save();
        $this->actingAs($user)->post("/procurement/invoices/{$inv->id}/cancel", [
            'reason' => 'Duplicate entry — supplier reissued',
        ])->assertRedirect();
        $this->assertSame('cancelled', $inv->fresh()->status);
    }

    // ---------------- interconnections (I-7 provenance) ----------------

    /** A GRN-posted movement surfaces its source document on the stock
     *  ledger: the GRN number and a deep link back to the PO. */
    public function test_grn_movement_provenance_on_stock_ledger(): void
    {
        $buyer = $this->makeUser();
        $approver = $this->colleague($buyer);
        $this->grant($buyer, ['B10.2' => ['view', 'create', 'edit'], 'B10.3' => ['create'],
            'B8.6' => ['view']]);
        $this->grant($approver, ['B10.2' => ['approve']]);
        $store = $this->store($buyer);
        $supplier = $this->supplier($buyer);
        $drug = $this->drug($buyer);
        TenantContext::set($buyer->company_id, $buyer->branch_id);

        $this->actingAs($buyer)->post('/procurement/orders', [
            'store_id' => $store->id, 'supplier_id' => $supplier->id, 'submit' => true,
            'lines' => [['drug_id' => $drug->id, 'quantity' => 4, 'unit_price' => 2.5]],
        ]);
        $po = PurchaseOrder::sole();
        $this->actingAs($approver)->post("/procurement/orders/{$po->id}/approve");
        $this->actingAs($buyer)->post("/procurement/orders/{$po->id}/receive", [
            'lines' => [['po_item_id' => $po->items()->first()->id,
                'qty_received' => 4, 'batch_no' => 'B-PRV', 'expires_at' => '2028-06-01']],
        ]);

        $grnNumber = GrnItem::sole()->note->grn_number;

        $this->actingAs($buyer)->get('/pharmacy/stock')
            ->assertOk()
            ->assertInertia(fn ($p) => $p
                ->component('Pharmacy/Stock')
                ->has('movements.0.source', fn ($s) => $s
                    ->where('label', $grnNumber)
                    ->where('url', "/procurement/orders/{$po->id}")));
    }

    // ---------------- document detail pages ----------------

    /** The requisition detail page: view-gated, renders lines + the
     *  approval trail + converted POs. */
    public function test_requisition_show_page(): void
    {
        $buyer = $this->makeUser();
        $approver = $this->colleague($buyer);
        $this->grant($buyer, ['B10.1' => ['view', 'create'],
            'B10.2' => ['view', 'create', 'edit']]);
        $this->grant($approver, ['B10.1' => ['approve'], 'B10.2' => ['approve']]);
        $this->store($buyer);
        $drug = $this->drug($buyer);
        $supplier = $this->supplier($buyer);
        TenantContext::set($buyer->company_id, $buyer->branch_id);

        $this->actingAs($buyer)->post('/procurement/requisitions', [
            'supplier_id' => $supplier->id, 'submit' => true,
            'lines' => [['drug_id' => $drug->id, 'quantity' => 7, 'note' => 'ward stock']],
        ]);
        $req = PurchaseRequisition::sole();

        // No B10.1.view → forbidden.
        $this->actingAs($approver)->get("/procurement/requisitions/{$req->id}")
            ->assertForbidden();

        // The requester reads the page and sees the line + submit trail.
        $this->actingAs($buyer)->get("/procurement/requisitions/{$req->id}")
            ->assertOk()
            ->assertInertia(fn ($p) => $p
                ->component('Procurement/RequisitionShow')
                ->where('requisition.number', $req->requisition_number)
                ->where('requisition.status', 'submitted')
                ->where('requisition.supplier', $supplier->name)
                ->has('items', 1)
                ->where('items.0.quantity', 7));

        // Convert to a PO → the show page lists the child order.
        $this->actingAs($approver)->post("/procurement/requisitions/{$req->id}/approve");
        $this->actingAs($buyer)->post('/procurement/orders', [
            'supplier_id' => $supplier->id, 'purchase_requisition_id' => $req->id, 'submit' => true,
            'lines' => [['drug_id' => $drug->id, 'quantity' => 7, 'unit_price' => 10]],
        ]);
        $po = PurchaseOrder::sole();

        $this->actingAs($buyer)->get("/procurement/requisitions/{$req->id}")
            ->assertInertia(fn ($p) => $p
                ->where('requisition.status', 'converted')
                ->has('orders', 1)
                ->where('orders.0.number', $po->po_number));
    }

    /** The registers take an optional from/to window — unset stays
     *  latest-first; a picked range bounds requisitions and orders by
     *  entry date and supplier invoices by their document date. */
    public function test_date_range_bounds_the_registers(): void
    {
        $buyer = $this->makeUser();
        $approver = $this->colleague($buyer);
        $this->grant($buyer, ['B10.1' => ['view', 'create'], 'B10.2' => ['view', 'create'],
            'B10.4' => ['view', 'create']]);
        $this->grant($approver, ['B10.1' => ['approve'], 'B10.2' => ['approve']]);
        $store = $this->store($buyer);
        $store->assignedUsers()->syncWithoutDetaching([$approver->id]);
        $supplier = $this->supplier($buyer);
        $drug = $this->drug($buyer);
        TenantContext::set($buyer->company_id, $buyer->branch_id);

        $this->actingAs($buyer)->post('/procurement/requisitions', [
            'store_id' => $store->id, 'supplier_id' => $supplier->id, 'submit' => true,
            'lines' => [['drug_id' => $drug->id, 'quantity' => 5]],
        ])->assertRedirect();
        $req = PurchaseRequisition::sole();
        $req->created_at = now()->subDays(5);
        $req->save();

        $this->actingAs($approver)->post("/procurement/requisitions/{$req->id}/approve")->assertRedirect();
        $this->actingAs($buyer)->post('/procurement/orders', [
            'store_id' => $store->id, 'supplier_id' => $supplier->id,
            'purchase_requisition_id' => $req->id,
            'lines' => [['drug_id' => $drug->id, 'quantity' => 5, 'unit_price' => 3]],
        ])->assertRedirect();
        $po = PurchaseOrder::sole();
        $po->created_at = now()->subDays(6);
        $po->save();

        $this->actingAs($buyer)->post('/procurement/invoices', [
            'supplier_id' => $supplier->id, 'invoice_no' => 'SUP-RANGE-1',
            'invoice_date' => now()->subDays(9)->toDateString(),
            'items' => [['drug_id' => $drug->id, 'quantity' => 5, 'unit_price' => 3]],
        ])->assertRedirect();

        $from = now()->subDays(10)->toDateString();
        $mid = now()->subDays(3)->toDateString();
        $today = now()->toDateString();

        // Unbounded default — latest-first, the register shows its row.
        $this->actingAs($buyer)->get('/procurement/requisitions')
            ->assertInertia(fn ($page) => $page->has('rows', 1));
        // A window that excludes the entry date hides the row.
        $this->actingAs($buyer)->get("/procurement/requisitions?from={$mid}&to={$today}")
            ->assertInertia(fn ($page) => $page->has('rows', 0));
        $this->actingAs($buyer)->get("/procurement/requisitions?from={$from}&to={$mid}")
            ->assertInertia(fn ($page) => $page->has('rows', 1)->where('filters.from', $from));

        $this->actingAs($buyer)->get("/procurement/orders?from={$mid}&to={$today}")
            ->assertInertia(fn ($page) => $page->has('rows', 0));
        $this->actingAs($buyer)->get("/procurement/orders?from={$from}&to={$mid}")
            ->assertInertia(fn ($page) => $page->has('rows', 1));

        // Supplier invoices bound on the DOCUMENT date, not entry time.
        $this->actingAs($buyer)->get("/procurement/invoices?from={$mid}&to={$today}")
            ->assertInertia(fn ($page) => $page->has('rows', 0));
        $this->actingAs($buyer)->get("/procurement/invoices?from={$from}&to={$mid}")
            ->assertInertia(fn ($page) => $page->has('rows', 1));

        // An inverted window resolves instead of silently emptying.
        $this->actingAs($buyer)->get("/procurement/requisitions?from={$mid}&to={$from}")
            ->assertInertia(fn ($page) => $page->has('rows', 1));
    }
}
