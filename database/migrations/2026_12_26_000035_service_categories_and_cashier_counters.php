<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A9.2 + A9.11 — service categories group the chargeable catalogue
 *  (service_items.service_category_id feeds billing/report splits);
 *  cashier counters name the tills a B9.8 shift opens at — the shift
 *  snapshots the counter NAME (D-8), so a renamed counter never
 *  rewrites history. `isInUse` matches on that stored name. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_categories', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('code', 40);
            $t->string('name');
            $t->string('description')->nullable();
            $t->unsignedInteger('display_order')->default(0);
            $t->boolean('active')->default(true);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->softDeletes();
            $t->unique(['company_id', 'code']);
            $t->index(['company_id', 'name']);
        });

        Schema::create('service_category_branch', function (Blueprint $t) {
            $t->id();
            $t->foreignId('service_category_id')->constrained('service_categories')->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $t->timestamps();
            $t->unique(['service_category_id', 'branch_id']);
        });

        Schema::table('service_items', function (Blueprint $t) {
            $t->foreignId('service_category_id')->nullable()->after('name')
                ->constrained('service_categories')->nullOnDelete();
        });

        Schema::create('cashier_counters', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('code', 40);
            $t->string('name');
            $t->string('description')->nullable();
            $t->unsignedInteger('display_order')->default(0);
            $t->boolean('active')->default(true);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->softDeletes();
            $t->unique(['company_id', 'code']);
            $t->index(['company_id', 'name']);
        });

        Schema::create('cashier_counter_branch', function (Blueprint $t) {
            $t->id();
            $t->foreignId('cashier_counter_id')->constrained('cashier_counters')->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $t->timestamps();
            $t->unique(['cashier_counter_id', 'branch_id']);
        });
    }

    public function down(): void
    {
        Schema::table('service_items', function (Blueprint $t) {
            $t->dropConstrainedForeignId('service_category_id');
        });
        Schema::dropIfExists('cashier_counter_branch');
        Schema::dropIfExists('cashier_counters');
        Schema::dropIfExists('service_category_branch');
        Schema::dropIfExists('service_categories');
    }
};
