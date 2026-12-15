<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A4.1 — Gender master. Carries the shared master fields:
        // code, name, description, display order, facility scope (pivot),
        // active flag and audit stamps; soft-deleted, never hard-removed.
        Schema::create('genders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('standard_code', 10); // M/F/O/U — HL7 + national reports
            $table->string('name');
            $table->text('description')->nullable();
            $table->unsignedInteger('display_order')->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->unique(['company_id', 'name']);
        });

        // Facility scope: empty = available in every facility.
        Schema::create('gender_branch', function (Blueprint $table) {
            $table->foreignId('gender_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['gender_id', 'branch_id']);
        });

        $companyId = DB::table('companies')->where('code', 'HQ')->value('id')
            ?? DB::table('companies')->insertGetId([
                'code' => 'HQ', 'name' => 'Main Clinic', 'is_active' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);

        foreach ([['M', 'Male', 1], ['F', 'Female', 2], ['O', 'Other', 3], ['U', 'Unknown', 4]] as [$code, $name, $order]) {
            DB::table('genders')->insert([
                'company_id' => $companyId,
                'code' => $code,
                'standard_code' => $code,
                'name' => $name,
                'display_order' => $order,
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('gender_branch');
        Schema::dropIfExists('genders');
    }
};
