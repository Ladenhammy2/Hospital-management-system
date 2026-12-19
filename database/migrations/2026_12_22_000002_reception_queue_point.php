<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The reception queue desk — a calling-only service point ahead of
 *  triage (B3.2): paid check-ins announce here, the call hands the
 *  patient a triage token. Both queue enums gain 'reception'. */
return new class extends Migration
{
    private const POINTS = [
        'reception', 'triage', 'consultation', 'lab', 'radiology',
        'pharmacy', 'billing',
    ];

    public function up(): void
    {
        Schema::table('queue_tokens', function (Blueprint $table) {
            $table->enum('service_point', self::POINTS)->change();
        });
        Schema::table('queue_counters', function (Blueprint $table) {
            $table->enum('service_point', self::POINTS)->change();
        });
    }

    public function down(): void
    {
        Schema::table('queue_tokens', function (Blueprint $table) {
            $table->enum('service_point', [
                'triage', 'consultation', 'lab', 'radiology', 'pharmacy', 'billing',
            ])->change();
        });
        Schema::table('queue_counters', function (Blueprint $table) {
            $table->enum('service_point', [
                'triage', 'consultation', 'lab', 'radiology', 'pharmacy', 'billing',
            ])->change();
        });
    }
};
