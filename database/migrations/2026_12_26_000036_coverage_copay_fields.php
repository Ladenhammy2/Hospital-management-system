<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A9.20 — coverage rules & co-pay. `sponsors.copay_pct` is the plan
 *  default; `patient_sponsors.copay_pct` overrides it per member.
 *  `patient_sponsors.covers_categories` is a JSON whitelist of
 *  service_category ids (A9.2) the plan pays for — NULL = covers
 *  everything. The claims/split-billing engine consumes both later;
 *  today they surface on the coverage record and the B9.5 payer pick. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sponsors', function (Blueprint $t) {
            $t->decimal('copay_pct', 5, 2)->nullable()->after('requires_preauth');
        });

        Schema::table('patient_sponsors', function (Blueprint $t) {
            $t->decimal('copay_pct', 5, 2)->nullable()->after('coverage_limit');
            $t->json('covers_categories')->nullable()->after('copay_pct');
        });
    }

    public function down(): void
    {
        Schema::table('patient_sponsors', function (Blueprint $t) {
            $t->dropColumn(['copay_pct', 'covers_categories']);
        });
        Schema::table('sponsors', function (Blueprint $t) {
            $t->dropColumn('copay_pct');
        });
    }
};
