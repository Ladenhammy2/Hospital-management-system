<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A4.11 — Location hierarchy table (self-referencing tree:
        // Country → State → County → Payam → Boma → Village). Built
        // now because A4.8 Nationality.country and A4.9 Ethnic
        // Group.region are L:Location links; the A4.11 management
        // page lands later and reuses this table.
        Schema::create('locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->string('level', 10); // country, state, county, payam, boma, village
            $table->foreignId('parent_id')->nullable()->constrained('locations')->nullOnDelete();
            $table->string('moh_code', 30)->nullable();
            $table->string('postal_code', 20)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->text('description')->nullable();
            $table->unsignedInteger('display_order')->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->index(['company_id', 'level', 'parent_id']);
        });

        Schema::create('location_branch', function (Blueprint $table) {
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['location_id', 'branch_id']);
        });

        $companyId = DB::table('companies')->where('code', 'HQ')->value('id');

        foreach ([
            ['ss', 'South Sudan'], ['ke', 'Kenya'], ['ug', 'Uganda'],
            ['et', 'Ethiopia'], ['sd', 'Sudan'], ['tz', 'Tanzania'],
            ['rw', 'Rwanda'], ['cd', 'DR Congo'], ['so', 'Somalia'],
            ['eg', 'Egypt'], ['ng', 'Nigeria'], ['ae', 'United Arab Emirates'],
            ['in', 'India'], ['gb', 'United Kingdom'], ['us', 'United States'],
        ] as $i => [$code, $name]) {
            DB::table('locations')->insert([
                'company_id' => $companyId,
                'code' => $code,
                'name' => $name,
                'level' => 'country',
                'display_order' => $i + 1,
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('location_branch');
        Schema::dropIfExists('locations');
    }
};
