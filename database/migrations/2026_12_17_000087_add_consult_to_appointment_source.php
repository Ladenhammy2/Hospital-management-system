<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B5.12 — bookings made from the consultation carry source `consult`;
 *  the column's enum (a DB-level CHECK) has to admit it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->enum('source', ['reception', 'walk_in', 'phone', 'portal', 'consult'])->change();
        });
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->enum('source', ['reception', 'walk_in', 'phone', 'portal'])->change();
        });
    }
};
