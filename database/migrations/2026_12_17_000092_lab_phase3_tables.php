<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B6 phase 3 — the remaining lab surfaces plus the restricted-class
 *  enforcement columns (S-8/S-9, C-11):
 *   lab_tests += consent_required        — C-11's "where configured":
 *                                          the master decides which
 *                                          restricted tests demand a
 *                                          consent flag at ordering.
 *   lab_order_items += consent_obtained/note — the recorded flag per line.
 *   lab_qc_records    — B6.9: control runs against a test/analyte —
 *                         level + expected band + observed value +
 *                         pass/fail; voided rows keep a reason (D-7).
 *   lab_analyzer_messages — B6.10: the interface log — one row per
 *                           analyzer message either way; status is the
 *                           mapping pipeline's read model (V-13's
 *                           ingest lands via LabAnalyzerService).
 *   lab_referrals     — B6.11: send-out tracking over an order item —
 *                         sent → received (result summary back) |
 *                         cancelled; the item's own status machine is
 *                         untouched (the returned result is keyed
 *                         through B6.5 like any other).
 *   lab_reagents      — B6.12: the consumable catalogue (company scope
 *                         + branch-owned stock).
 *   lab_stock_movements — B6.12: the I-1 movement ledger — balances are
 *                         derived, never stored; usage pulls batches
 *                         FEFO and refuses expired stock (I-2) and
 *                         negative balances (I-3). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lab_tests', function (Blueprint $table) {
            $table->boolean('consent_required')->default(false)->after('restricted');
        });

        Schema::table('lab_order_items', function (Blueprint $table) {
            $table->boolean('consent_obtained')->default(false)->after('diagnosis_id');
            $table->string('consent_note', 300)->nullable()->after('consent_obtained');
        });

        Schema::create('lab_qc_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('lab_test_id')->nullable()->constrained('lab_tests')->nullOnDelete();
            $table->foreignId('lab_test_parameter_id')->nullable()->constrained('lab_test_parameters')->nullOnDelete();
            $table->timestamp('performed_at');
            $table->string('control_level', 60);                    // e.g. "Level 1", "Normal control"
            $table->decimal('expected_low', 12, 4)->nullable();
            $table->decimal('expected_high', 12, 4)->nullable();
            $table->string('observed_value', 100);                  // numeric or qualitative
            $table->boolean('passed');
            $table->string('instrument_name', 120)->nullable();
            $table->string('notes', 500)->nullable();
            $table->string('status', 12)->default('recorded');      // recorded | voided
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->string('voided_reason', 300)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['branch_id', 'performed_at']);
        });

        Schema::create('lab_analyzer_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->string('analyzer_name', 80);
            $table->string('direction', 10);                        // inbound | outbound
            $table->string('message_type', 40)->nullable();         // order | result | ack | query…
            $table->string('status', 12)->default('received');      // received | mapped | error | sent
            $table->string('external_ref', 80)->nullable();         // the analyzer's own frame id
            $table->string('summary', 300);                         // one-line human read of the frame
            $table->text('payload')->nullable();                    // raw message for forensics
            $table->string('error_detail', 500)->nullable();
            $table->foreignId('lab_result_id')->nullable()->constrained('lab_results')->nullOnDelete();
            $table->timestamp('occurred_at');
            $table->timestamp('processed_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['branch_id', 'occurred_at']);
            $table->index(['analyzer_name', 'status']);
        });

        Schema::create('lab_referrals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('lab_order_item_id')->constrained('lab_order_items');
            $table->string('referred_to', 150);                     // the outside laboratory
            $table->string('reference', 80)->nullable();            // their dispatch/waybill no
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('sent_at');
            $table->date('expected_back_on')->nullable();
            $table->string('status', 12)->default('sent');          // sent | received | cancelled
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('received_at')->nullable();
            $table->string('result_summary', 1000)->nullable();     // what came back on paper/portal
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancelled_reason', 300)->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['branch_id', 'status']);
        });

        Schema::create('lab_reagents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->string('code', 30);
            $table->string('name', 120);
            $table->foreignId('unit_of_measure_id')->nullable()->constrained('units_of_measure')->nullOnDelete();
            $table->decimal('reorder_level', 12, 3)->nullable();    // below this the row flags low
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['branch_id', 'code']);
        });

        Schema::create('lab_stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('lab_reagent_id')->constrained('lab_reagents');
            $table->string('type', 12);                             // receipt | usage | adjustment
            $table->decimal('quantity', 12, 3);                     // signed: + in, − out
            $table->string('batch_no', 60)->nullable();
            $table->date('expires_at')->nullable();
            $table->string('reason', 300)->nullable();              // mandatory on usage/adjustment (I-5)
            $table->foreignId('lab_order_item_id')->nullable()->constrained('lab_order_items')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['lab_reagent_id', 'created_at']);        // the balance scan
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_stock_movements');
        Schema::dropIfExists('lab_reagents');
        Schema::dropIfExists('lab_referrals');
        Schema::dropIfExists('lab_analyzer_messages');
        Schema::dropIfExists('lab_qc_records');
        Schema::table('lab_order_items', function (Blueprint $table) {
            $table->dropColumn(['consent_obtained', 'consent_note']);
        });
        Schema::table('lab_tests', function (Blueprint $table) {
            $table->dropColumn('consent_required');
        });
    }
};
