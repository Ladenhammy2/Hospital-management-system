<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A4.12 — Relationship type master; inverse_id pairs Parent↔Child.
        Schema::create('relationship_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->foreignId('inverse_id')->nullable()->constrained('relationship_types')->nullOnDelete();
            $table->boolean('can_be_nok')->default(true);
            $table->boolean('can_be_guarantor')->default(false);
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

        Schema::create('relationship_type_branch', function (Blueprint $table) {
            $table->foreignId('relationship_type_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['relationship_type_id', 'branch_id']);
        });

        $companyId = DB::table('companies')->where('code', 'HQ')->value('id');

        $seed = [];
        foreach ([
            ['spouse', 'Spouse', 'spouse', true, true],
            ['parent', 'Parent', 'child', true, true],
            ['child', 'Child', 'parent', true, false],
            ['sibling', 'Sibling', 'sibling', true, true],
            ['guardian', 'Guardian', null, true, true],
            ['friend', 'Friend', null, true, false],
            ['other', 'Other', null, false, false],
        ] as $i => [$code, $name, $inverse, $nok, $guarantor]) {
            $seed[$code] = [
                'company_id' => $companyId,
                'code' => $code,
                'name' => $name,
                '_inverse' => $inverse,
                'can_be_nok' => $nok,
                'can_be_guarantor' => $guarantor,
                'display_order' => $i + 1,
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        $ids = [];
        foreach ($seed as $code => $row) {
            $ids[$code] = DB::table('relationship_types')->insertGetId(collect($row)->except('_inverse')->all());
        }
        foreach ($seed as $code => $row) {
            if ($row['_inverse']) {
                DB::table('relationship_types')->where('id', $ids[$code])
                    ->update(['inverse_id' => $ids[$row['_inverse']]]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('relationship_type_branch');
        Schema::dropIfExists('relationship_types');
    }
};
