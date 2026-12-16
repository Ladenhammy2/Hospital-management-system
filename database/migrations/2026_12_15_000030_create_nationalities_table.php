<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A4.8 — Nationality master; country links to the country-level
        // locations seeded in 000028, iso_code is the 2–3 letter ISO code.
        Schema::create('nationalities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->foreignId('country_id')->constrained('locations')->restrictOnDelete();
            $table->string('iso_code', 3);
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

        Schema::create('nationality_branch', function (Blueprint $table) {
            $table->foreignId('nationality_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['nationality_id', 'branch_id']);
        });

        $companyId = DB::table('companies')->where('code', 'HQ')->value('id');
        $countryId = fn (string $code) => DB::table('locations')
            ->where('company_id', $companyId)->where('code', $code)->value('id');

        foreach ([
            ['ssd', 'South Sudanese', 'ss', 'SS'],
            ['ken', 'Kenyan', 'ke', 'KE'],
            ['uga', 'Ugandan', 'ug', 'UG'],
            ['eth', 'Ethiopian', 'et', 'ET'],
            ['sdn', 'Sudanese', 'sd', 'SD'],
            ['tza', 'Tanzanian', 'tz', 'TZ'],
            ['rwa', 'Rwandan', 'rw', 'RW'],
            ['con', 'Congolese', 'cd', 'CD'],
            ['som', 'Somali', 'so', 'SO'],
            ['egy', 'Egyptian', 'eg', 'EG'],
            ['nga', 'Nigerian', 'ng', 'NG'],
        ] as $i => [$code, $name, $countryCode, $iso]) {
            DB::table('nationalities')->insert([
                'company_id' => $companyId,
                'code' => $code,
                'name' => $name,
                'country_id' => $countryId($countryCode),
                'iso_code' => $iso,
                'display_order' => $i + 1,
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('nationality_branch');
        Schema::dropIfExists('nationalities');
    }
};
