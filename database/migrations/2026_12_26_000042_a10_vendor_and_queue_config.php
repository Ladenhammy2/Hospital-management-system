<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A10.7 — vendor categories: groupings over the A8.14 supplier
        // master (pharmaceuticals, equipment, consumables…).
        Schema::create('vendor_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name');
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
        Schema::create('vendor_category_branch', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_category_id')->constrained('vendor_categories')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['vendor_category_id', 'branch_id'], 'vend_cat_branch_unique');
        });
        Schema::table('suppliers', function (Blueprint $table) {
            $table->foreignId('vendor_category_id')->nullable()->after('name')
                ->constrained('vendor_categories')->nullOnDelete();
        });

        // A10.3 — service points: the physical desks/counters a queue
        // lane is called from ("Reception desk 1", "Triage room 2").
        // Branch-owned furniture — no facilities pivot.
        Schema::create('service_points', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->string('point', 30); // the queue lane it serves — a VisitService::SERVICE_FLOW key
            $table->string('code', 30);
            $table->string('name', 100);
            $table->string('description', 300)->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['branch_id', 'code']);
            $table->unique(['branch_id', 'name']);
        });
        // The desk that announced a token — nullable; the queue works
        // with no counters defined.
        Schema::table('queue_tokens', function (Blueprint $table) {
            $table->foreignId('counter_id')->nullable()->after('service_point')
                ->constrained('service_points')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('queue_tokens', function (Blueprint $table) {
            $table->dropConstrainedForeignId('counter_id');
        });
        Schema::dropIfExists('service_points');
        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('vendor_category_id');
        });
        Schema::dropIfExists('vendor_category_branch');
        Schema::dropIfExists('vendor_categories');
    }
};
