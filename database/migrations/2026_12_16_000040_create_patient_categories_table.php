<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A9.3 stub — price lists exist so patient categories can hold
        // a real default_price_list_id link. The full A9.3 page (tariff
        // line items etc.) expands this table later; nothing rebuilds.
        Schema::create('price_lists', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name');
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

        Schema::create('price_list_branch', function (Blueprint $table) {
            $table->foreignId('price_list_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['price_list_id', 'branch_id']);
        });

        // A4.14 — Patient categories: the group a patient belongs to for
        // pricing and policy (General, Staff, VIP, Charity, Insured…).
        Schema::create('patient_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->foreignId('default_price_list_id')->nullable()
                ->constrained('price_lists')->nullOnDelete();
            $table->string('payer_type', 20);
            $table->decimal('default_discount_pct', 5, 2)->default(0);
            $table->boolean('requires_sponsor')->default(false);
            $table->boolean('requires_approval')->default(false);
            $table->string('colour_tag', 20)->nullable();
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

        Schema::create('patient_category_branch', function (Blueprint $table) {
            $table->foreignId('patient_category_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['patient_category_id', 'branch_id']);
        });

        $companyId = DB::table('companies')->where('code', 'HQ')->value('id');

        foreach ([
            ['std', 'Standard', 'Default hospital tariff for self-paying patients', 1],
            ['staff', 'Staff rates', 'Reduced tariff for staff and their dependants', 2],
            ['char', 'Charity', 'Fully subsidised tariff for charity cases', 3],
            ['corp', 'Corporate', 'Negotiated tariff for corporate account patients', 4],
        ] as [$code, $name, $desc, $order]) {
            DB::table('price_lists')->insert([
                'company_id' => $companyId,
                'code' => $code,
                'name' => $name,
                'description' => $desc,
                'display_order' => $order,
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $lists = DB::table('price_lists')->where('company_id', $companyId)->pluck('id', 'code');

        // Same key set on every row — bulk insert() binds positionally.
        foreach ([
            ['gen', 'General', 'std', 'self', 0, false, false, null],
            ['stf', 'Staff', 'staff', 'self', 0, false, true, 'blue'],
            ['dep', 'Staff dependant', 'staff', 'self', 0, false, true, 'blue'],
            ['vip', 'VIP', 'std', 'self', 0, false, true, 'purple'],
            ['cha', 'Charity', 'char', 'charity', 100, true, true, 'green'],
            ['ins', 'Insured', 'std', 'insurer', 0, true, false, 'amber'],
            ['cor', 'Corporate', 'corp', 'employer', 0, false, false, 'gray'],
        ] as $i => [$code, $name, $list, $payer, $disc, $sponsor, $approval, $colour]) {
            DB::table('patient_categories')->insert([
                'company_id' => $companyId,
                'code' => $code,
                'name' => $name,
                'default_price_list_id' => $lists[$list] ?? null,
                'payer_type' => $payer,
                'default_discount_pct' => $disc,
                'requires_sponsor' => $sponsor,
                'requires_approval' => $approval,
                'colour_tag' => $colour,
                'display_order' => $i + 1,
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('patient_category_branch');
        Schema::dropIfExists('patient_categories');
        Schema::dropIfExists('price_list_branch');
        Schema::dropIfExists('price_lists');
    }
};
