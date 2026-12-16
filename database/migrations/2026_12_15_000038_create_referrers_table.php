<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A4.16 — Referring facilities / doctors: external entities that
        // refer patients in or receive referrals out. type discriminates
        // facility vs doctor; facility_level required for facilities;
        // parent_id links a doctor to their facility.
        Schema::create('referrers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->string('type', 10); // facility | doctor
            $table->string('facility_level', 20)->nullable();
            $table->foreignId('location_id')->nullable()->constrained('locations')->nullOnDelete();
            $table->string('phone', 30)->nullable();
            $table->string('email', 100)->nullable();
            $table->string('contact_person', 100)->nullable();
            $table->string('moh_code', 30)->nullable();
            $table->string('specialty', 100)->nullable(); // TODO: L:Specialty link when a Specialty master exists
            $table->foreignId('parent_id')->nullable()->constrained('referrers')->nullOnDelete();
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

        Schema::create('referrer_branch', function (Blueprint $table) {
            $table->foreignId('referrer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['referrer_id', 'branch_id']);
        });

        $companyId = DB::table('companies')->where('code', 'HQ')->value('id');
        $ss = DB::table('locations')->where('company_id', $companyId)->where('code', 'ss')->value('id');

        $juba = DB::table('referrers')->insertGetId([
            'company_id' => $companyId,
            'code' => 'jth',
            'name' => 'Juba Teaching Hospital',
            'type' => 'facility',
            'facility_level' => 'hospital',
            'location_id' => $ss,
            'display_order' => 1,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('referrers')->insert([
            [
                'company_id' => $companyId,
                'code' => 'bsh',
                'name' => 'Bentiu State Hospital',
                'type' => 'facility',
                'facility_level' => 'hospital',
                'location_id' => $ss,
                'specialty' => null,
                'parent_id' => null,
                'display_order' => 2,
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'company_id' => $companyId,
                'code' => 'drj',
                'name' => 'Dr. James Okot',
                'type' => 'doctor',
                // Key set must match the row above: bulk insert() binds
                // values positionally, so missing keys shift columns.
                'facility_level' => null,
                'location_id' => null,
                'specialty' => 'General Practice',
                'parent_id' => $juba,
                'display_order' => 3,
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('referrer_branch');
        Schema::dropIfExists('referrers');
    }
};
