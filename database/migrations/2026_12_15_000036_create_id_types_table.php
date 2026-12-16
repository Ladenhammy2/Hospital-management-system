<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A4.13 — ID type master: documents accepted at registration.
        // format_pattern validates the ID number; must_be_unique blocks
        // the same ID number on two patients.
        Schema::create('id_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->string('format_pattern')->nullable();
            $table->string('example', 100)->nullable();
            $table->boolean('has_expiry')->default(true);
            $table->boolean('must_be_unique')->default(true);
            $table->boolean('accepted_for_insurance')->default(false);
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

        Schema::create('id_type_branch', function (Blueprint $table) {
            $table->foreignId('id_type_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['id_type_id', 'branch_id']);
        });

        $companyId = DB::table('companies')->where('code', 'HQ')->value('id');

        foreach ([
            ['nid', 'National ID', null, 'e.g. SSD-1234567', true, true, true],
            ['pp', 'Passport', null, 'e.g. P0123456', true, true, true],
            ['ref', 'Refugee ID', null, 'UNHCR card number', true, true, false],
            ['dl', 'Driver\'s Licence', null, null, true, true, false],
            ['bc', 'Birth Certificate', null, null, false, true, false],
            ['sid', 'Staff ID', null, 'Hospital-issued ID', true, true, false],
        ] as $i => [$code, $name, $pattern, $example, $expiry, $unique, $insurance]) {
            DB::table('id_types')->insert([
                'company_id' => $companyId,
                'code' => $code,
                'name' => $name,
                'format_pattern' => $pattern,
                'example' => $example,
                'has_expiry' => $expiry,
                'must_be_unique' => $unique,
                'accepted_for_insurance' => $insurance,
                'display_order' => $i + 1,
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('id_type_branch');
        Schema::dropIfExists('id_types');
    }
};
