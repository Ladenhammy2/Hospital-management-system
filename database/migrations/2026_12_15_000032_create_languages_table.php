<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A4.10 — Language master; is_available marks languages offered
        // in SMS templates and prints.
        Schema::create('languages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->string('iso_code', 8);
            $table->boolean('is_available')->default(false);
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

        Schema::create('language_branch', function (Blueprint $table) {
            $table->foreignId('language_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['language_id', 'branch_id']);
        });

        $companyId = DB::table('companies')->where('code', 'HQ')->value('id');

        foreach ([
            ['en', 'English', 'en', true],
            ['ar', 'Arabic', 'ar', true],
            ['din', 'Dinka', 'din', false],
            ['nus', 'Nuer', 'nus', false],
            ['bfa', 'Bari', 'bfa', false],
            ['zne', 'Zande', 'zne', false],
            ['swa', 'Swahili', 'sw', true],
            ['fre', 'French', 'fr', true],
            ['amh', 'Amharic', 'am', false],
        ] as $i => [$code, $name, $iso, $available]) {
            DB::table('languages')->insert([
                'company_id' => $companyId,
                'code' => $code,
                'name' => $name,
                'iso_code' => $iso,
                'is_available' => $available,
                'display_order' => $i + 1,
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('language_branch');
        Schema::dropIfExists('languages');
    }
};
