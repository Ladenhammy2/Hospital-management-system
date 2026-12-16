<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A4.7 — Education level master; rank orders levels lowest→highest.
        Schema::create('education_levels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->unsignedSmallInteger('rank');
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

        Schema::create('education_level_branch', function (Blueprint $table) {
            $table->foreignId('education_level_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['education_level_id', 'branch_id']);
        });

        $companyId = DB::table('companies')->where('code', 'HQ')->value('id');

        foreach ([
            ['none', 'No formal education', 0],
            ['prim', 'Primary', 10],
            ['sec', 'Secondary', 20],
            ['dip', 'Diploma / Certificate', 30],
            ['bach', 'Bachelor degree', 40],
            ['post', 'Postgraduate', 50],
            ['unk', 'Unknown', 99],
        ] as $i => [$code, $name, $rank]) {
            DB::table('education_levels')->insert([
                'company_id' => $companyId,
                'code' => $code,
                'name' => $name,
                'rank' => $rank,
                'display_order' => $i + 1,
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('education_level_branch');
        Schema::dropIfExists('education_levels');
    }
};
