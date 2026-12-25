<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A8 drug-side masters: item categories + sub-categories, generic
 *  names, drug classes, manufacturers, storage conditions (A8.1/2/4/5/
 *  13/19 — six FK columns on drugs), the Rx-writing vocabularies
 *  (A8.10 sig templates, A8.11 durations) and the A8.17 formulary
 *  flag. All standard shared-master shape + facilities pivot. */
return new class extends Migration
{
    public function up(): void
    {
        $master = function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('code', 30);
            $t->string('name', 100);
            $t->text('description')->nullable();
            $t->unsignedSmallInteger('display_order')->default(0);
            $t->boolean('active')->default(true);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->softDeletes();
            $t->unique(['company_id', 'code']);
            $t->unique(['company_id', 'name']);
        };
        $pivot = function (string $table, string $fk) {
            Schema::create($table, function (Blueprint $t) use ($fk) {
                $t->id();
                $t->foreignId($fk)->constrained()->cascadeOnDelete();
                $t->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
                $t->timestamps();
                $t->unique([$fk, 'branch_id']);
            });
        };

        // ---------- A8.1 + A8.2 — catalogue grouping ----------
        Schema::create('item_categories', $master);
        $pivot('item_category_branch', 'item_category_id');
        Schema::create('item_subcategories', function (Blueprint $t) use ($master) {
            $master($t);
            $t->foreignId('item_category_id')->nullable()
                ->constrained('item_categories')->nullOnDelete();
        });
        $pivot('item_subcategory_branch', 'item_subcategory_id');

        // ---------- A8.4 / A8.5 / A8.13 / A8.19 ----------
        Schema::create('generic_names', $master);
        $pivot('generic_name_branch', 'generic_name_id');
        Schema::create('drug_classes', $master);
        $pivot('drug_class_branch', 'drug_class_id');
        Schema::create('manufacturers', $master);
        $pivot('manufacturer_branch', 'manufacturer_id');
        Schema::create('storage_conditions', $master);
        $pivot('storage_condition_branch', 'storage_condition_id');

        // ---------- A8.10 / A8.11 — Rx-writing vocabularies ----------
        Schema::create('sig_templates', $master);   // name = the sig text
        $pivot('sig_template_branch', 'sig_template_id');
        Schema::create('durations', function (Blueprint $t) use ($master) {
            $master($t);
            // The day count the row pre-fills — name is the label.
            $t->unsignedSmallInteger('days');
        });
        $pivot('duration_branch', 'duration_id');

        // ---------- drugs — six catalogue FKs + the formulary flag ----------
        Schema::table('drugs', function (Blueprint $t) {
            $t->foreignId('item_category_id')->nullable()->after('dosage_form_id')
                ->constrained('item_categories')->nullOnDelete();
            $t->foreignId('item_subcategory_id')->nullable()->after('item_category_id')
                ->constrained('item_subcategories')->nullOnDelete();
            $t->foreignId('generic_name_id')->nullable()->after('item_subcategory_id')
                ->constrained('generic_names')->nullOnDelete();
            $t->foreignId('drug_class_id')->nullable()->after('generic_name_id')
                ->constrained('drug_classes')->nullOnDelete();
            $t->foreignId('manufacturer_id')->nullable()->after('drug_class_id')
                ->constrained('manufacturers')->nullOnDelete();
            $t->foreignId('storage_condition_id')->nullable()->after('manufacturer_id')
                ->constrained('storage_conditions')->nullOnDelete();
            // A8.17 — NULL = unassessed (no warning either way),
            // true = on the EML, false = off-formulary (Rx soft-warns).
            $t->boolean('is_formulary')->nullable()->after('pregnancy_caution');
        });
    }

    public function down(): void
    {
        Schema::table('drugs', function (Blueprint $t) {
            $t->dropConstrainedForeignId('item_category_id');
            $t->dropConstrainedForeignId('item_subcategory_id');
            $t->dropConstrainedForeignId('generic_name_id');
            $t->dropConstrainedForeignId('drug_class_id');
            $t->dropConstrainedForeignId('manufacturer_id');
            $t->dropConstrainedForeignId('storage_condition_id');
            $t->dropColumn('is_formulary');
        });
        foreach ([
            'duration_branch', 'durations',
            'sig_template_branch', 'sig_templates',
            'storage_condition_branch', 'storage_conditions',
            'manufacturer_branch', 'manufacturers',
            'drug_class_branch', 'drug_classes',
            'generic_name_branch', 'generic_names',
            'item_subcategory_branch', 'item_subcategories',
            'item_category_branch', 'item_categories',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
