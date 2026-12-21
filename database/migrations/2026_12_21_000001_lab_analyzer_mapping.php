<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B6.10 frame→result mapping — the dialect seam and message provenance:
 *
 *   lab_test_parameters += analyzer_code — the code an instrument uses
 *      for this analyte in its frames (HL7 OBX-3, CSV column); when
 *      null the parameter's own `code` is the frame code. One column
 *      per parameter keeps the alias cheap — per-instrument dialects
 *      differ in FRAME shape (the parser's job), rarely in the code
 *      set (the alias's job).
 *   lab_analyzer_messages += integration_key_id — which credential
 *      wrote the frame (V-13's defined mapping is auditable: the key
 *      pins analyzer + branch; a revoked key's historical frames stay
 *      attributable — nullOnDelete keeps forensics).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lab_test_parameters', function (Blueprint $table) {
            $table->string('analyzer_code', 40)->nullable()->after('code');
            $table->index(['company_id', 'analyzer_code']);
        });

        Schema::table('lab_analyzer_messages', function (Blueprint $table) {
            $table->foreignId('integration_key_id')->nullable()->after('analyzer_name')
                ->constrained('integration_keys')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('lab_analyzer_messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('integration_key_id');
        });
        Schema::table('lab_test_parameters', function (Blueprint $table) {
            $table->dropIndex(['company_id', 'analyzer_code']);
            $table->dropColumn('analyzer_code');
        });
    }
};
