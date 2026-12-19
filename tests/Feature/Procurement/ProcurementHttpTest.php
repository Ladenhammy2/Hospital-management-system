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

        // 1. requisition — create + submit.
        $this->actingAs($buyer)->post('/procurement/requisitions', [
            'store_id' => $store->id,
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

        $this->actingAs($user)->post('/procurement/requisitions', [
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
}
