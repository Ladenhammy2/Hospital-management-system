<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B9.8 — cashier shifts (F-6): every payment/refund binds to the
 *  cashier's OPEN shift at a counter. Closing declares counted cash;
 *  the expected amount is derived from the bound ledger legs and a
 *  non-zero variance needs a reason. A closed shift goes read-only
 *  until a supervisor approves it (Z-4 — approver ≠ cashier). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cashier_shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('cashier_id')->constrained('users')->restrictOnDelete();
            $table->string('shift_number', 30);
            $table->string('counter', 60)->nullable();      // till/desk label — master in a later pass
            $table->decimal('opening_float', 12, 2)->default(0);
            $table->string('status', 12)->default('open');  // open | closed | approved
            $table->decimal('declared_cash', 12, 2)->nullable(); // counted at close
            $table->decimal('expected_cash', 12, 2)->nullable(); // ledger-derived snapshot
            $table->decimal('variance', 12, 2)->nullable();      // declared − expected
            $table->string('variance_reason', 300)->nullable();  // mandatory when variance ≠ 0
            $table->string('note', 300)->nullable();
            $table->timestamp('opened_at');
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->string('approval_note', 300)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'shift_number'], 'shift_number_unique');
            $table->index(['cashier_id', 'status'], 'shift_cashier_idx');
            $table->index(['branch_id', 'status', 'opened_at'], 'shift_queue_idx');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('cashier_shift_id')->nullable()->after('invoice_id')
                ->constrained('cashier_shifts')->restrictOnDelete();
            $table->index(['cashier_shift_id', 'status'], 'pay_shift_idx');
        });
        Schema::table('refunds', function (Blueprint $table) {
            $table->foreignId('cashier_shift_id')->nullable()->after('invoice_id')
                ->constrained('cashier_shifts')->restrictOnDelete();
            $table->index(['cashier_shift_id', 'status'], 'ref_shift_idx');
        });
    }

    public function down(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cashier_shift_id');
        });
        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cashier_shift_id');
        });
        Schema::dropIfExists('cashier_shifts');
    }
};
