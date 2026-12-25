<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A1.11 — hospital profile: letterhead identity fields on the own
 *  company row. logo_path lives on the private disk (S-17) and is
 *  served through an authorised stream route. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('logo_path')->nullable()->after('address');
            $table->string('registration_no')->nullable()->after('logo_path');
            $table->string('tagline')->nullable()->after('registration_no');
            $table->string('website')->nullable()->after('tagline');
            $table->text('letterhead_footer')->nullable()->after('website');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['logo_path', 'registration_no', 'tagline', 'website', 'letterhead_footer']);
        });
    }
};
