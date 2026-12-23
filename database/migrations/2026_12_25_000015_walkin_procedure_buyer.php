<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B4.7 — anonymous walk-in procedures: a patient straight off the
 *  street with no file can have a minor procedure on a captured
 *  name + gender. The desk document carries the buyer (mirroring
 *  B7.6's `imaging_orders.buyer_*` and B8.3's
 *  `dispensations.buyer_*`); the shell visit it hangs on got its
 *  nullable patient_id from the imaging buyer migration already. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('procedure_orders', function (Blueprint $table) {
            $table->string('buyer_first_name', 60)->nullable()->after('clinical_note');
            $table->string('buyer_middle_name', 60)->nullable()->after('buyer_first_name');
            $table->string('buyer_last_name', 60)->nullable()->after('buyer_middle_name');
            $table->unsignedSmallInteger('buyer_age')->nullable()->after('buyer_last_name');
            $table->foreignId('buyer_gender_id')->nullable()->after('buyer_age')
                ->constrained('genders')->nullOnDelete();
            $table->string('buyer_name', 150)->nullable()->after('buyer_gender_id');
        });
    }

    public function down(): void
    {
        Schema::table('procedure_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('buyer_gender_id');
            $table->dropColumn([
                'buyer_first_name', 'buyer_middle_name', 'buyer_last_name',
                'buyer_age', 'buyer_name',
            ]);
        });
    }
};
