<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // B1.8 — sponsor registry: the organisations that pay for care
        // (insurers, employers, government schemes, charities). Standard
        // master shape + sponsor_type/contact/price-list extras.
        Schema::create('sponsors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name', 100);
            $table->string('sponsor_type', 30); // insurer | employer | government | charity
            $table->string('contact_person', 150)->nullable();
            $table->string('contact_phone', 40)->nullable();
            $table->string('contact_email', 190)->nullable();
            $table->foreignId('default_price_list_id')->nullable()->constrained('price_lists')->nullOnDelete();
            $table->text('description')->nullable();
            $table->unsignedSmallInteger('display_order')->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['company_id', 'code']);
            $table->unique(['company_id', 'name']);
        });

        // Optional facility restriction — empty = all facilities.
        Schema::create('sponsor_branch', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sponsor_id')->constrained('sponsors')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['sponsor_id', 'branch_id']);
        });

        // The link row: "this patient is covered by this sponsor under
        // member/policy X". One row per coverage — validity dates +
        // is_primary drive the payer pick in B1.9 and (later) billing.
        Schema::create('patient_sponsors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->foreignId('sponsor_id')->constrained('sponsors')->cascadeOnDelete();

            $table->string('member_no', 60)->nullable();
            $table->string('policy_no', 60)->nullable();
            $table->date('valid_from')->nullable();
            $table->date('valid_to')->nullable();
            $table->decimal('coverage_limit', 12, 2)->nullable();
            $table->boolean('is_primary')->default(false);
            $table->string('notes', 500)->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes(); // D-7

            $table->index(['patient_id', 'is_primary']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('patient_sponsors');
        Schema::dropIfExists('sponsor_branch');
        Schema::dropIfExists('sponsors');
    }
};
