<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A4.15 — Referral source master: how the patient came to the
        // hospital. source_type buckets each row for reporting.
        Schema::create('referral_sources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->string('source_type', 20);
            $table->boolean('requires_referral_document')->default(false);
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

        Schema::create('referral_source_branch', function (Blueprint $table) {
            $table->foreignId('referral_source_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['referral_source_id', 'branch_id']);
        });

        $companyId = DB::table('companies')->where('code', 'HQ')->value('id');

        foreach ([
            ['self', 'Self referral', 'self', false],
            ['fac', 'Health facility referral', 'facility', true],
            ['doc', 'Private doctor referral', 'doctor', true],
            ['ngo', 'NGO / aid programme', 'ngo', true],
            ['chw', 'Community health worker', 'chw', true],
            ['pol', 'Police / authority', 'police', true],
            ['oth', 'Other', 'other', false],
        ] as $i => [$code, $name, $type, $doc]) {
            DB::table('referral_sources')->insert([
                'company_id' => $companyId,
                'code' => $code,
                'name' => $name,
                'source_type' => $type,
                'requires_referral_document' => $doc,
                'display_order' => $i + 1,
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('referral_source_branch');
        Schema::dropIfExists('referral_sources');
    }
};
