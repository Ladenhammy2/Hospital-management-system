<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B8.3 — the walk-in buyer is now captured structured: first/second/
 *  last name + age + gender (gender_id → the genders master, same as
 *  patients). `buyer_name` stays — it holds the composed display name
 *  every downstream list (queue, cashier desk, audit) already reads. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dispensations', function (Blueprint $table) {
            $table->string('buyer_first_name', 100)->nullable()->after('buyer_name');
            $table->string('buyer_middle_name', 100)->nullable()->after('buyer_first_name');
            $table->string('buyer_last_name', 100)->nullable()->after('buyer_middle_name');
            $table->unsignedTinyInteger('buyer_age')->nullable()->after('buyer_last_name');
            $table->foreignId('buyer_gender_id')->nullable()->after('buyer_age')->constrained('genders')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('dispensations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('buyer_gender_id');
            $table->dropColumn(['buyer_first_name', 'buyer_middle_name', 'buyer_last_name', 'buyer_age']);
        });
    }
};
