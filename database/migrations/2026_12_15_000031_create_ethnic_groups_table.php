<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A4.9 — Ethnic group / tribe master; parent_id nests a clan
        // under its tribe, region_id links the area of origin.
        Schema::create('ethnic_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->foreignId('parent_id')->nullable()->constrained('ethnic_groups')->nullOnDelete();
            $table->foreignId('region_id')->nullable()->constrained('locations')->nullOnDelete();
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

        Schema::create('ethnic_group_branch', function (Blueprint $table) {
            $table->foreignId('ethnic_group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['ethnic_group_id', 'branch_id']);
        });

        $companyId = DB::table('companies')->where('code', 'HQ')->value('id');

        foreach ([
            ['din', 'Dinka'], ['nue', 'Nuer'], ['shi', 'Shilluk'],
            ['bar', 'Bari'], ['zan', 'Zande / Azande'], ['top', 'Toposa'],
            ['mur', 'Murle'], ['any', 'Anyuak'], ['oth', 'Other'],
        ] as $i => [$code, $name]) {
            DB::table('ethnic_groups')->insert([
                'company_id' => $companyId,
                'code' => $code,
                'name' => $name,
                'display_order' => $i + 1,
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ethnic_group_branch');
        Schema::dropIfExists('ethnic_groups');
    }
};
