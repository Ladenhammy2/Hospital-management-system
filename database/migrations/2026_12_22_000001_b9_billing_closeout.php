<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B9 closeout — the billing domain's remaining tables:
 *   service_items (A9.1 catalogue; `billing_trigger` arms the B9.2
 *     auto-charge at visit registration / consultation start)
 *   service_item_prices (A9.4 tariffs — effective-dated, M-6/Z-4
 *     pending→approved like drug_prices)
 *   invoices.payer / patient_sponsor_id / visit_id (B9.5 credit
 *     billing — the sponsor the bill sits against; visit anchors the
 *     auto-billed invoice)
 *   invoice_items.service_item_id + billing_tag (catalogue provenance
 *     + the auto-bill dedupe key — one 'registration' line per invoice)
 *   invoice_discounts (B9.6 — pending approval, then a negative
 *     ledger line keeps F-1/F-10 pure)
 *   insurance_claims (B9.4 — the prepared claim shell B11 ships on)
 *   patient_deposits + deposit_applications (B9.11 — advance money,
 *     F-6 shift-bound, F-5 idempotent). */
return new class extends Migration
{
    public function up(): void
    {
        // ---------- A9.1 — the chargeable service catalogue ----------
        Schema::create('service_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name', 150);
            $table->string('description', 500)->nullable();
            // B9.2 — the one event this item auto-bills on (one per
            // company per trigger, enforced in the controller).
            $table->string('billing_trigger', 20)->nullable(); // registration | consult
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code'], 'sitems_code_unique');
        });

        Schema::create('service_item_branch', function (Blueprint $table) {
            $table->id();
            $table->foreignId('service_item_id')->constrained('service_items')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['service_item_id', 'branch_id'], 'sitem_branch_unique');
        });

        // ---------- A9.4 — tariffs (drug_prices convention) ----------
        Schema::create('service_item_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_item_id')->constrained('service_items')->cascadeOnDelete();
            $table->foreignId('patient_category_id')->nullable()->constrained('patient_categories')->nullOnDelete();
            $table->decimal('price', 12, 2);
            $table->date('effective_from');
            $table->string('status', 12)->default('pending'); // pending | approved | superseded
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['service_item_id', 'status', 'effective_from'], 'sprice_resolve_idx');
        });

        // ---------- invoices — payer (B9.5) + visit anchor (B9.2) ----------
        Schema::table('invoices', function (Blueprint $table) {
            $table->string('payer', 12)->default('patient')->after('status'); // patient | sponsor
            $table->foreignId('patient_sponsor_id')->nullable()->after('payer')
                ->constrained('patient_sponsors')->nullOnDelete();
            $table->foreignId('visit_id')->nullable()->after('encounter_id')
                ->constrained('visits')->nullOnDelete();
            $table->index(['payer', 'status'], 'inv_payer_idx');
        });

        // ---------- invoice_items — catalogue provenance + dedupe tag ----------
        Schema::table('invoice_items', function (Blueprint $table) {
            $table->foreignId('service_item_id')->nullable()->after('source_id')
                ->constrained('service_items')->nullOnDelete();
            $table->string('billing_tag', 30)->nullable()->after('service_item_id');
            // One auto-billed line per tag per invoice (sqlite counts
            // NULLs as distinct — manual lines never collide).
            $table->unique(['invoice_id', 'billing_tag'], 'ii_billingtag_unique');
        });

        // ---------- B9.6 — discount / waiver approval ----------
        Schema::create('invoice_discounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->string('kind', 10);                       // discount | waiver
            $table->string('mode', 8);                        // percent | amount
            $table->decimal('value', 10, 2);                  // 0-100 % or flat
            $table->decimal('amount', 12, 2)->default(0);     // computed at approval
            $table->string('reason', 300);                    // F-4 — mandatory
            $table->string('status', 12)->default('pending'); // pending | approved | rejected | reversed
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 300)->nullable();
            // The ledger line the approval posted (F-1 — reversal removes nothing).
            $table->foreignId('invoice_item_id')->nullable()->constrained('invoice_items')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['invoice_id', 'status'], 'disc_invoice_idx');
        });

        // ---------- B9.4 — claim preparation shell (B11 ships the rest) ----------
        Schema::create('insurance_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->string('claim_number', 30);
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->foreignId('patient_sponsor_id')->nullable()->constrained('patient_sponsors')->nullOnDelete();
            $table->foreignId('sponsor_id')->nullable()->constrained('sponsors')->nullOnDelete();
            $table->decimal('amount', 12, 2);
            $table->string('status', 12)->default('draft');   // draft | submitted
            $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'claim_number'], 'claim_number_unique');
            $table->unique('invoice_id', 'claim_invoice_unique'); // one claim per invoice
        });

        // ---------- B9.11 — deposits / advances ----------
        Schema::create('patient_deposits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->string('deposit_number', 30);
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->decimal('amount', 12, 2);                 // money taken
            $table->string('method', 30)->default('cash');
            $table->string('reference', 60)->nullable();
            $table->string('client_ref', 64)->nullable();     // F-5 / V-8
            $table->foreignId('cashier_shift_id')->nullable()->constrained('cashier_shifts')->nullOnDelete();
            $table->string('status', 12)->default('posted');  // posted | reversed | exhausted
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('received_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->string('reversed_reason', 300)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'deposit_number'], 'dep_number_unique');
            $table->unique(['patient_id', 'client_ref'], 'dep_clientref_unique');
            $table->index(['patient_id', 'status'], 'dep_patient_idx');
        });

        Schema::create('deposit_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('deposit_id')->constrained('patient_deposits')->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            // The RCP row minted on apply — receipt vocabulary preserved.
            $table->foreignId('payment_id')->nullable()->constrained('payments')->nullOnDelete();
            $table->decimal('amount', 12, 2);
            $table->foreignId('applied_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();

            $table->index(['deposit_id'], 'depapp_deposit_idx');
            $table->index(['invoice_id'], 'depapp_invoice_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deposit_applications');
        Schema::dropIfExists('patient_deposits');
        Schema::dropIfExists('insurance_claims');
        Schema::dropIfExists('invoice_discounts');
        Schema::table('invoice_items', function (Blueprint $table) {
            $table->dropUnique('ii_billingtag_unique');
            $table->dropColumn(['service_item_id', 'billing_tag']);
        });
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropIndex('inv_payer_idx');
            $table->dropColumn(['payer', 'patient_sponsor_id', 'visit_id']);
        });
        Schema::dropIfExists('service_item_prices');
        Schema::dropIfExists('service_item_branch');
        Schema::dropIfExists('service_items');
    }
};
