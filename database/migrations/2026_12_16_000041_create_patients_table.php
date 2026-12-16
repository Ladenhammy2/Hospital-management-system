<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // D-10 — atomic number sequences (MRN, visit, receipt…). One row
        // per document type per company; next_number is bumped under
        // lockForUpdate so numbers are never reused or skipped by races.
        Schema::create('number_sequences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('document_type', 30);
            $table->string('prefix', 20)->default('');
            $table->unsignedBigInteger('next_number')->default(1);
            $table->unsignedTinyInteger('pad_length')->default(6);
            $table->timestamps();

            $table->unique(['company_id', 'document_type']);
        });

        // B1.1 — the permanent patient record. Facility-owned (D-4):
        // branch_id is the registering facility, server-derived from the
        // actor's context — never client input (S-2, S-7).
        Schema::create('patients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('mrn', 20);
            $table->timestamp('registered_at');
            $table->boolean('is_unidentified')->default(false);
            $table->foreignId('merged_into_id')->nullable()
                ->constrained('patients')->nullOnDelete();

            $table->foreignId('title_id')->nullable()->constrained('titles')->nullOnDelete();
            $table->string('first_name', 60);
            $table->string('middle_name', 60)->nullable();
            $table->string('last_name', 60);

            $table->foreignId('gender_id')->constrained('genders');
            $table->date('dob')->nullable();
            $table->boolean('dob_estimated')->default(false); // D-6
            $table->unsignedSmallInteger('estimated_age_years')->nullable();
            $table->unsignedTinyInteger('estimated_age_months')->nullable();

            $table->string('phone', 30);
            $table->string('alt_phone', 30)->nullable();
            $table->string('email', 190)->nullable();

            $table->foreignId('id_type_id')->nullable()->constrained('id_types')->nullOnDelete();
            $table->string('id_number', 60)->nullable();

            $table->foreignId('nationality_id')->nullable()->constrained('nationalities')->nullOnDelete();
            $table->foreignId('ethnic_group_id')->nullable()->constrained('ethnic_groups')->nullOnDelete();
            $table->foreignId('religion_id')->nullable()->constrained('religions')->nullOnDelete();
            $table->foreignId('marital_status_id')->nullable()->constrained('marital_statuses')->nullOnDelete();
            $table->foreignId('occupation_id')->nullable()->constrained('occupations')->nullOnDelete();
            $table->foreignId('education_level_id')->nullable()->constrained('education_levels')->nullOnDelete();
            $table->foreignId('language_id')->nullable()->constrained('languages')->nullOnDelete();

            $table->foreignId('location_id')->constrained('locations');
            $table->string('landmark', 190)->nullable();

            $table->foreignId('blood_group_id')->nullable()->constrained('blood_groups')->nullOnDelete();
            $table->foreignId('patient_category_id')->constrained('patient_categories');
            $table->foreignId('referral_source_id')->nullable()->constrained('referral_sources')->nullOnDelete();

            // Minimum next-of-kin set from B1.1; B1.5 expands contacts.
            $table->string('nok_name', 100);
            $table->foreignId('nok_relationship_id')->constrained('relationship_types');
            $table->string('nok_phone', 30);

            $table->string('photo_path')->nullable();
            $table->string('status', 20)->default('active'); // D-9: active | dormant | deceased

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'mrn']);
            $table->index(['company_id', 'last_name', 'first_name']);
            $table->index(['company_id', 'phone']);
            $table->index(['company_id', 'id_number']);
        });

        // Seed the MRN sequence for the default tenant — A1.9 manages it.
        $companyId = DB::table('companies')->where('code', 'HQ')->value('id');
        DB::table('number_sequences')->insert([
            'company_id' => $companyId,
            'document_type' => 'MRN',
            'prefix' => 'MRN-',
            'next_number' => 1,
            'pad_length' => 6,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('patients');
        Schema::dropIfExists('number_sequences');
    }
};
