<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B5.10 — a letter whose reason comes from the A5.14 catalogue
 *  (`referral_reason_id`) has no mandatory free-text `reason`; the
 *  column becomes optional detail on top of the linked reason. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('referrals', function (Blueprint $table) {
            $table->string('reason', 500)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('referrals', function (Blueprint $table) {
            $table->string('reason', 500)->nullable(false)->change();
        });
    }
};
