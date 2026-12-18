<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B8 — pharmacy dispensing: the stock foundation + dispense documents.
 *
 *   suppliers                A8.14 — batch receipt provenance (B10 reuses).
 *   stock_adjustment_reasons A8.22 — master reasons for any non-clinical
 *                            movement; `requires_approval` = the I-5/Z-4
 *                            "approval where configured" switch.
 *   stock_return_reasons     A8.23 — `restock` gates whether a returned
 *                            item may re-shelf or must write off.
 *   pharmacy_batches         Store-level batch: expiry + quarantine. Balance
 *                            is NEVER a column — derived from movements (I-1).
 *   pharmacy_stock_movements Append-only ledger (I-1/D-7). Signed quantity;
 *                            FEFO reads it batch-wise (I-2); negative stock
 *                            rejected unless store.allow_negative (I-3).
 *   drug_prices              A8.24 — effective-dated (M-2), two-person
 *                            approval before use (M-6/Z-4).
 *   invoices/invoice_items/payments — minimal B9.1/B9.3 core so dispensing
 *                            posts the charge in the same transaction (I-4).
 *                            `payments` exists because the configured flow
 *                            may be pay-first: a dispense can then gate on
 *                            invoice.status='paid'.
 *   dispensations / _items / _item_batches — the dispense document; one per
 *                            prescription fulfilment or counter sale (B8.3).
 *                            `witness_id` = the second signature every
 *                            controlled line requires.
 *   controlled_drug_register I-10 — append-only register, one row per
 *                            controlled movement with running batch balance.
 */
return new class extends Migration
{
    public function up(): void
    {
        // ---------- A8.x masters (shared-master shape + branch pivot) ----------
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->string('contact_person')->nullable();
            $table->string('phone', 60)->nullable();
            $table->string('email')->nullable();
            $table->string('address')->nullable();
            $table->text('description')->nullable();
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->unique(['company_id', 'name']);
        });
        Schema::create('supplier_branch', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained('suppliers')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['supplier_id', 'branch_id'], 'sup_branch_unique');
        });

        foreach ([
            // singular => table; the flag columns differ per master.
            'stock_adjustment_reasons' => 'stock_adjustment_reason',
            'stock_return_reasons' => 'stock_return_reason',
        ] as $t => $singular) {
            Schema::create($t, function (Blueprint $table) use ($t) {
                $table->id();
                $table->foreignId('company_id')->constrained()->cascadeOnDelete();
                $table->string('code', 30);
                $table->string('name', 100);
                $table->string('description', 1000)->nullable();
                // A8.22 → approval gate (I-5/Z-4); A8.23 → reshelve gate.
                if ($t === 'stock_adjustment_reasons') {
                    $table->boolean('requires_approval')->default(false);
                } else {
                    $table->boolean('restock')->default(false);
                }
                $table->unsignedSmallInteger('display_order')->default(0);
                $table->boolean('active')->default(true);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->softDeletes();

                $table->unique(['company_id', 'code']);
                $table->unique(['company_id', 'name']);
            });
            Schema::create($t.'_branch', function (Blueprint $table) use ($t, $singular) {
                $table->id();
                $table->foreignId("{$singular}_id")->constrained($t, 'id', "{$singular}_id_fk")->cascadeOnDelete();
                $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
                $table->timestamps();
                $table->unique(["{$singular}_id", 'branch_id'], "{$singular}_br_unique");
            });
        }

        // ---------- Stock foundation ----------
        Schema::create('pharmacy_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->foreignId('drug_id')->constrained('drugs')->cascadeOnDelete();
            $table->string('batch_no', 60);
            $table->date('expires_at')->nullable();
            $table->date('received_at')->nullable();
            $table->decimal('unit_cost', 12, 2)->nullable(); // I-8 — gated column
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
            $table->boolean('quarantined')->default(false);   // I-2 — cannot issue
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['store_id', 'drug_id', 'batch_no'], 'pb_store_drug_batch_unique');
            $table->index(['drug_id', 'expires_at'], 'pb_fefo_idx');
        });

        Schema::create('pharmacy_stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->foreignId('drug_id')->constrained('drugs')->cascadeOnDelete();
            $table->foreignId('pharmacy_batch_id')->nullable()->constrained('pharmacy_batches')->nullOnDelete();
            // receipt | issue | dispense | return_in | return_writeoff |
            // adjustment | transfer_out | transfer_in | expiry_writeoff
            $table->string('type', 20);
            $table->decimal('quantity', 12, 3);              // signed: +in / −out
            $table->foreignId('adjustment_reason_id')->nullable()->constrained('stock_adjustment_reasons')->nullOnDelete();
            $table->foreignId('return_reason_id')->nullable()->constrained('stock_return_reasons')->nullOnDelete();
            $table->string('source_type', 40)->nullable();   // e.g. dispensation_item
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('note', 300)->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['store_id', 'drug_id', 'type'], 'psm_store_drug_idx');
            $table->index(['pharmacy_batch_id'], 'psm_batch_idx');
            $table->index(['source_type', 'source_id'], 'psm_source_idx');
        });

        // ---------- A8.24 — effective-dated pricing (M-2), approved (M-6) ----------
        Schema::create('drug_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('drug_id')->constrained('drugs')->cascadeOnDelete();
            $table->foreignId('patient_category_id')->nullable()->constrained('patient_categories')->nullOnDelete();
            $table->decimal('price', 12, 2);
            $table->date('effective_from');
            $table->string('status', 12)->default('pending'); // pending | approved | superseded
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'drug_id', 'patient_category_id', 'effective_from'], 'dp_resolve_idx');
        });

        // ---------- Minimal invoice core (I-4 charge side; B9 completes it) ----------
        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('patient_id')->nullable()->constrained('patients')->nullOnDelete();
            $table->foreignId('encounter_id')->nullable()->constrained('encounters')->nullOnDelete();
            $table->string('invoice_number', 30);
            $table->string('status', 12)->default('unpaid');  // unpaid | part_paid | paid | cancelled
            $table->decimal('total', 12, 2)->default(0);
            $table->decimal('paid_total', 12, 2)->default(0);
            $table->string('source_type', 40)->nullable();    // dispensation | manual | service…
            $table->unsignedBigInteger('source_id')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'invoice_number'], 'inv_number_unique');
            $table->index(['branch_id', 'status', 'created_at'], 'inv_queue_idx');
            $table->index(['patient_id', 'status'], 'inv_patient_idx');
            $table->index(['source_type', 'source_id'], 'inv_source_idx');
        });

        Schema::create('invoice_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->string('description', 200);
            $table->decimal('quantity', 10, 2);
            $table->decimal('unit_price', 12, 2);
            $table->decimal('total', 12, 2);
            $table->string('source_type', 40)->nullable();    // dispensation_item…
            $table->unsignedBigInteger('source_id')->nullable();
            $table->boolean('price_unresolved')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['invoice_id'], 'ii_invoice_idx');
            $table->index(['source_type', 'source_id'], 'ii_source_idx');
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->string('receipt_number', 30);
            $table->decimal('amount', 12, 2);
            $table->string('method', 30)->default('cash');    // cash|mobile|card|bank — A9.6 master in B9
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('received_at')->nullable();
            $table->string('status', 12)->default('posted');  // posted | reversed
            $table->string('reversed_reason', 300)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'receipt_number'], 'pay_receipt_unique');
            $table->index(['invoice_id', 'status'], 'pay_invoice_idx');
        });

        // ---------- The dispense document ----------
        Schema::create('dispensations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->string('dispensation_number', 30);
            $table->foreignId('prescription_id')->nullable()->constrained('prescriptions')->nullOnDelete();
            $table->foreignId('patient_id')->nullable()->constrained('patients')->nullOnDelete();
            $table->foreignId('encounter_id')->nullable()->constrained('encounters')->nullOnDelete();
            $table->string('buyer_name', 150)->nullable();    // B8.3 anonymous OTC
            $table->foreignId('pharmacist_id')->nullable()->constrained('users')->nullOnDelete(); // C-9
            $table->foreignId('witness_id')->nullable()->constrained('users')->nullOnDelete();       // controlled double-signature
            $table->string('status', 12)->default('completed'); // completed | cancelled
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancelled_reason', 300)->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'dispensation_number'], 'dsp_number_unique');
            $table->index(['branch_id', 'status', 'created_at'], 'dsp_queue_idx');
            $table->index(['prescription_id'], 'dsp_rx_idx');
            $table->index(['store_id'], 'dsp_store_idx');
        });

        Schema::create('dispensation_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('dispensation_id')->constrained('dispensations')->cascadeOnDelete();
            $table->foreignId('prescription_item_id')->nullable()->constrained('prescription_items')->nullOnDelete();
            $table->foreignId('drug_id')->nullable()->constrained('drugs')->nullOnDelete();
            $table->string('other_drug', 200)->nullable();     // unchecked Rx lines / free OTC
            $table->decimal('quantity', 10, 2);
            $table->string('quantity_unit', 15);
            $table->decimal('unit_price', 12, 2)->default(0);  // snapshot at post time
            $table->decimal('line_total', 12, 2)->default(0);
            $table->string('status', 12)->default('dispensed'); // dispensed | returned | substituted
            $table->decimal('returned_qty', 10, 2)->default(0);
            $table->foreignId('substituted_for_item_id')->nullable()->constrained('dispensation_items')->nullOnDelete();
            $table->string('substitution_reason', 300)->nullable();
            $table->string('pick_reason', 300)->nullable();     // FEFO override — I-2 audited
            $table->string('counselling_note', 500)->nullable(); // B8.8
            $table->foreignId('counselled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('counselled_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['dispensation_id'], 'di_dsp_idx');
            $table->index(['prescription_item_id', 'status'], 'di_rxitem_idx');
        });

        Schema::create('dispensation_item_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('dispensation_item_id')->constrained('dispensation_items')->cascadeOnDelete();
            $table->foreignId('pharmacy_batch_id')->constrained('pharmacy_batches')->cascadeOnDelete();
            $table->decimal('quantity', 10, 2);
            $table->date('expires_at')->nullable();            // snapshot at pick time
            $table->timestamps();

            $table->unique(['dispensation_item_id', 'pharmacy_batch_id'], 'dib_item_batch_unique');
        });

        // ---------- I-10 controlled register ----------
        Schema::create('controlled_drug_register', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->foreignId('drug_id')->constrained('drugs')->cascadeOnDelete();
            $table->foreignId('pharmacy_batch_id')->nullable()->constrained('pharmacy_batches')->nullOnDelete();
            $table->foreignId('dispensation_item_id')->nullable()->constrained('dispensation_items')->nullOnDelete();
            $table->foreignId('pharmacy_stock_movement_id')->nullable()->constrained('pharmacy_stock_movements')->nullOnDelete();
            $table->foreignId('patient_id')->nullable()->constrained('patients')->nullOnDelete();
            $table->foreignId('prescriber_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('pharmacist_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('witness_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 20);                        // dispense | return_in | adjustment
            $table->decimal('quantity', 10, 2);                // signed
            $table->decimal('balance_after', 10, 2);           // batch running balance — reconciliation target
            $table->string('note', 300)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['store_id', 'drug_id', 'created_at'], 'cdr_register_idx');
        });

        // ---------- Column additions ----------
        Schema::table('drugs', function (Blueprint $table) {
            $table->unsignedInteger('reorder_level')->nullable(); // A8.20 → B8.6 badge
        });
        Schema::table('stores', function (Blueprint $table) {
            $table->boolean('allow_negative')->default(false);    // I-3
        });
        Schema::table('prescription_items', function (Blueprint $table) {
            $table->decimal('dispensed_qty', 10, 2)->default(0);
            // statuses grow: …→ part_dispensed → dispensed (D-9 list on the model)
        });
    }

    public function down(): void
    {
        Schema::table('prescription_items', fn (Blueprint $t) => $t->dropColumn('dispensed_qty'));
        Schema::table('stores', fn (Blueprint $t) => $t->dropColumn('allow_negative'));
        Schema::table('drugs', fn (Blueprint $t) => $t->dropColumn('reorder_level'));

        Schema::dropIfExists('controlled_drug_register');
        Schema::dropIfExists('dispensation_item_batches');
        Schema::dropIfExists('dispensation_items');
        Schema::dropIfExists('dispensations');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('invoice_items');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('drug_prices');
        Schema::dropIfExists('pharmacy_stock_movements');
        Schema::dropIfExists('pharmacy_batches');
        Schema::dropIfExists('stock_return_reason_branch');
        Schema::dropIfExists('stock_return_reasons');
        Schema::dropIfExists('stock_adjustment_reason_branch');
        Schema::dropIfExists('stock_adjustment_reasons');
        Schema::dropIfExists('supplier_branch');
        Schema::dropIfExists('suppliers');
    }
};
