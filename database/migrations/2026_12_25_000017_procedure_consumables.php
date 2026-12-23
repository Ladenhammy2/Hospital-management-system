<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B4.10 — consumable deduction. Completing a procedure pulls the
 *  materials it used out of stock: consumables are `drugs` rows flagged
 *  `is_consumable` (they batch, expire, FEFO and reorder on the existing
 *  pharmacy machinery); `procedure_consumables` is the kit map —
 *  which items a procedure expects to consume and how much; the room
 *  points at its store via `rooms.store_id`; and
 *  `procedure_order_item_usages` is the per-item receipt of what was
 *  actually consumed (the ledger legs it posts carry
 *  source_type=procedure_order_item — I-1). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('drugs', function (Blueprint $table) {
            // Consumables ride the drug catalogue (batch + FEFO +
            // reorder inherit) but are never prescribable — the
            // dispensing desks filter them out.
            $table->boolean('is_consumable')->default(false)->after('pregnancy_caution');
        });

        Schema::table('rooms', function (Blueprint $table) {
            // The store this room draws consumables from — e.g. the
            // theatre store attached to Operating Theatre 1.
            $table->foreignId('store_id')->nullable()->after('clinic_id')
                ->constrained('stores')->nullOnDelete();
        });

        Schema::create('procedure_consumables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('procedure_id')->constrained('procedures')->cascadeOnDelete();
            $table->foreignId('drug_id')->constrained('drugs')->cascadeOnDelete();
            $table->decimal('default_qty', 10, 3);
            $table->string('unit_label', 20)->nullable();   // piece / sachet / ml / pair …
            $table->boolean('required')->default(false);    // flagged lines warn unconfirmed at complete
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['procedure_id', 'drug_id'], 'proc_consumables_proc_drug');
        });

        Schema::create('procedure_order_item_usages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('procedure_order_item_id')->constrained('procedure_order_items')->cascadeOnDelete();
            $table->foreignId('drug_id')->constrained('drugs');
            $table->decimal('qty_used', 10, 3);
            // FEFO couldn't cover the full qty — the legs posted what
            // stock allowed (only relevant under the no-negative
            // policy; allow_negative stores never short).
            $table->boolean('stock_short')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['procedure_order_item_id', 'drug_id'], 'proc_usages_item_drug');
            $table->index(['drug_id', 'created_at'], 'proc_usages_drug');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('procedure_order_item_usages');
        Schema::dropIfExists('procedure_consumables');
        Schema::table('rooms', fn (Blueprint $table) => $table->dropConstrainedForeignId('store_id'));
        Schema::table('drugs', fn (Blueprint $table) => $table->dropColumn('is_consumable'));
    }
};
