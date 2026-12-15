<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A4.2 — Title (form of address) master.
        Schema::create('titles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->foreignId('gender_id')->nullable()->constrained('genders')->nullOnDelete();
            $table->boolean('is_professional')->default(false);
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

        Schema::create('title_branch', function (Blueprint $table) {
            $table->foreignId('title_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['title_id', 'branch_id']);
        });

        $companyId = DB::table('companies')->where('code', 'HQ')->value('id')
            ?? DB::table('companies')->insertGetId([
                'code' => 'HQ', 'name' => 'Main Clinic', 'is_active' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);

        $genderId = fn (string $code) => DB::table('genders')
            ->where('company_id', $companyId)->where('code', $code)->value('id');

        foreach ([
            ['mr', 'Mr', 'M', false, 1],
            ['mrs', 'Mrs', 'F', false, 2],
            ['miss', 'Miss', 'F', false, 3],
            ['ms', 'Ms', 'F', false, 4],
            ['mstr', 'Master', 'M', false, 5],
            ['dr', 'Dr', null, true, 6],
            ['prof', 'Prof', null, true, 7],
            ['rev', 'Rev', null, true, 8],
        ] as [$code, $name, $gender, $professional, $order]) {
            DB::table('titles')->insert([
                'company_id' => $companyId,
                'code' => $code,
                'name' => $name,
                'gender_id' => $gender ? $genderId($gender) : null,
                'is_professional' => $professional,
                'display_order' => $order,
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('title_branch');
        Schema::dropIfExists('titles');
    }
};
