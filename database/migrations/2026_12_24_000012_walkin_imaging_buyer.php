<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B7.6 — anonymous walk-in imaging: a patient straight off the
 *  street with no file can be imaged on a captured name + gender.
 *  The desk document carries the buyer (mirroring the counter
 *  sale's `dispensations.buyer_*`); the shell visit it hangs on
 *  gets a nullable patient_id; the invoice it bills was already
 *  nullable-patient for the same reason (B8.3). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('visits', function (Blueprint $table) {
            $table->unsignedBigInteger('patient_id')->nullable()->change();
        });

        Schema::table('imaging_orders', function (Blueprint $table) {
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
        Schema::table('imaging_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('buyer_gender_id');
            $table->dropColumn([
                'buyer_first_name', 'buyer_middle_name', 'buyer_last_name',
                'buyer_age', 'buyer_name',
            ]);
        });

        Schema::table('visits', function (Blueprint $table) {
            $table->unsignedBigInteger('patient_id')->nullable(false)->change();
        });
    }
};
