<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A4.6 — Occupation master; occupation_group buckets rows for
        // occupational-health statistics.
        Schema::create('occupations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->string('occupation_group', 100)->nullable();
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

        Schema::create('occupation_branch', function (Blueprint $table) {
            $table->foreignId('occupation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['occupation_id', 'branch_id']);
        });

        $companyId = DB::table('companies')->where('code', 'HQ')->value('id');

        foreach ([
            ['hw', 'Health worker', 'Formal sector'],
            ['farm', 'Farmer', 'Agriculture'],
            ['std', 'Student', 'Education'],
            ['civ', 'Civil servant', 'Formal sector'],
            ['teach', 'Teacher', 'Formal sector'],
            ['trade', 'Trader', 'Informal sector'],
            ['drv', 'Driver', 'Transport'],
            ['unemp', 'Unemployed', null],
            ['other', 'Other', null],
        ] as $i => [$code, $name, $group]) {
            DB::table('occupations')->insert([
                'company_id' => $companyId,
                'code' => $code,
                'name' => $name,
                'occupation_group' => $group,
                'display_order' => $i + 1,
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('occupation_branch');
        Schema::dropIfExists('occupations');
    }
};
