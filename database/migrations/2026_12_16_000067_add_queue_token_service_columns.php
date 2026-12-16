<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B3.2 — desk operations need two more facts on a token: when the
 *  patient reached the desk (started_at — with done_at this yields
 *  service time) and how many recalls a no-answer patient needed.
 *  Both nullable/defaulted so existing tokens stay valid. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('queue_tokens', function (Blueprint $table) {
            $table->timestamp('started_at')->nullable()->after('called_at');
            $table->unsignedSmallInteger('recall_count')->default(0)->after('done_at');
        });
    }

    public function down(): void
    {
        Schema::table('queue_tokens', function (Blueprint $table) {
            $table->dropColumn(['started_at', 'recall_count']);
        });
    }
};
