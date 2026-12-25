<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A9.18 insurance plans (products under a sponsor) + A9.21 packages
 *  (service bundles charged as one line). */
return new class extends Migration
{
    public function up(): void
    {
        // A9.18 — a sponsor's product catalogue: "NHIF Supa", "Jubilee
        // Gold". The link row (patient_sponsors) references the plan;
        // plan defaults cascade where the member row is silent
        // (copay → coverage_limit → category whitelist).
        Schema::create('insurance_plans', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('sponsor_id')->constrained()->cascadeOnDelete();
            $t->string('code', 30);
            $t->string('name', 100);
            $t->decimal('copay_pct', 5, 2)->nullable();
            $t->decimal('coverage_limit', 12, 2)->nullable();
            $t->json('covers_categories')->nullable();      // service_category ids, NULL = all
            $t->text('description')->nullable();
            $t->unsignedSmallInteger('display_order')->default(0);
            $t->boolean('active')->default(true);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->softDeletes();

            $t->unique(['company_id', 'code']);
            $t->unique(['sponsor_id', 'name']);            // plan names repeat across sponsors
        });

        Schema::create('insurance_plan_branch', function (Blueprint $t) {
            $t->id();
            $t->foreignId('insurance_plan_id')->constrained('insurance_plans')->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $t->timestamps();
            $t->unique(['insurance_plan_id', 'branch_id']);
        });

        Schema::table('patient_sponsors', function (Blueprint $t) {
            $t->foreignId('insurance_plan_id')->nullable()->after('sponsor_id')
                ->constrained('insurance_plans')->nullOnDelete();
        });

        // A9.21 — bundles. `price` set = flat bundle price; NULL =
        // worth = sum of the components' resolved prices.
        Schema::create('packages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('code', 30);
            $t->string('name', 100);
            $t->decimal('price', 12, 2)->nullable();
            $t->text('description')->nullable();
            $t->unsignedSmallInteger('display_order')->default(0);
            $t->boolean('active')->default(true);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->softDeletes();
            $t->unique(['company_id', 'code']);
            $t->unique(['company_id', 'name']);
        });

        Schema::create('package_branch', function (Blueprint $t) {
            $t->id();
            $t->foreignId('package_id')->constrained('packages')->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $t->timestamps();
            $t->unique(['package_id', 'branch_id']);
        });

        Schema::create('package_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('package_id')->constrained('packages')->cascadeOnDelete();
            $t->foreignId('service_item_id')->constrained()->cascadeOnDelete();
            $t->decimal('quantity', 10, 2)->default(1);
            $t->timestamps();
            $t->unique(['package_id', 'service_item_id']);
        });

        // Expansion marker — the charged header line and its zero-price
        // component detail rows carry the package they came from.
        Schema::table('invoice_items', function (Blueprint $t) {
            $t->foreignId('package_id')->nullable()->after('service_item_id')
                ->constrained('packages')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('invoice_items', function (Blueprint $t) {
            $t->dropConstrainedForeignId('package_id');
        });
        Schema::dropIfExists('package_items');
        Schema::dropIfExists('package_branch');
        Schema::dropIfExists('packages');
        Schema::table('patient_sponsors', function (Blueprint $t) {
            $t->dropConstrainedForeignId('insurance_plan_id');
        });
        Schema::dropIfExists('insurance_plan_branch');
        Schema::dropIfExists('insurance_plans');
    }
};
