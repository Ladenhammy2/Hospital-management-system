<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A4.4 — Blood group master: ABO + Rh plus the receive/donate
        // compatibility matrix used as blood-bank reference info.
        Schema::create('blood_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->string('abo_group', 5)->nullable();   // A, B, AB, O (Unknown row has none)
            $table->string('rh_factor', 10)->nullable();  // Positive, Negative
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

        Schema::create('blood_group_branch', function (Blueprint $table) {
            $table->foreignId('blood_group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['blood_group_id', 'branch_id']);
        });

        // Self-referencing compatibility links; kind: receive_from | donate_to.
        Schema::create('blood_group_links', function (Blueprint $table) {
            $table->foreignId('blood_group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('related_id')->constrained('blood_groups')->cascadeOnDelete();
            $table->string('kind', 15);
            $table->timestamps();

            $table->primary(['blood_group_id', 'related_id', 'kind']);
        });

        $companyId = DB::table('companies')->where('code', 'HQ')->value('id');

        $groups = [
            'O-' => ['O', 'Negative'], 'O+' => ['O', 'Positive'],
            'A-' => ['A', 'Negative'], 'A+' => ['A', 'Positive'],
            'B-' => ['B', 'Negative'], 'B+' => ['B', 'Positive'],
            'AB-' => ['AB', 'Negative'], 'AB+' => ['AB', 'Positive'],
            'Unknown' => [null, null],
        ];

        $ids = [];
        $order = 0;
        foreach ($groups as $name => [$abo, $rh]) {
            $ids[$name] = DB::table('blood_groups')->insertGetId([
                'company_id' => $companyId,
                'code' => strtolower(str_replace(['+', '-'], ['p', 'n'], $name)),
                'name' => $name,
                'abo_group' => $abo,
                'rh_factor' => $rh,
                'display_order' => ++$order,
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Medically standard compatibility: who each group can receive from.
        $receiveFrom = [
            'O-' => ['O-'],
            'O+' => ['O+', 'O-'],
            'A-' => ['A-', 'O-'],
            'A+' => ['A+', 'A-', 'O+', 'O-'],
            'B-' => ['B-', 'O-'],
            'B+' => ['B+', 'B-', 'O+', 'O-'],
            'AB-' => ['AB-', 'A-', 'B-', 'O-'],
            'AB+' => ['AB+', 'AB-', 'A+', 'A-', 'B+', 'B-', 'O+', 'O-'],
        ];

        foreach ($receiveFrom as $name => $sources) {
            foreach ($sources as $source) {
                DB::table('blood_group_links')->insert([
                    'blood_group_id' => $ids[$name],
                    'related_id' => $ids[$source],
                    'kind' => 'receive_from',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                DB::table('blood_group_links')->insert([
                    'blood_group_id' => $ids[$source],
                    'related_id' => $ids[$name],
                    'kind' => 'donate_to',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('blood_group_links');
        Schema::dropIfExists('blood_group_branch');
        Schema::dropIfExists('blood_groups');
    }
};
