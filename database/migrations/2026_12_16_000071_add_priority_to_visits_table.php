<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B4.2 — triage priority assessment on the visit: emergency /
 *  urgent / routine, NULL = not yet assessed. The assessment carries
 *  its own note + who/when (priority_note, priority_set_by,
 *  priority_set_at) — separate from triage_notes, which is the
 *  send-to-doctor routing handoff.
 *
 *  Priority drives queue ORDER, never gates movement: waiting lists
 *  and call-next sort emergency → urgent → routine → unassessed,
 *  then token order. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('visits', function (Blueprint $table) {
            $table->string('priority', 10)->nullable()->after('status');
            $table->string('priority_note', 500)->nullable()->after('triage_notes');
            $table->foreignId('priority_set_by')->nullable()
                ->after('priority_note')->constrained('users')->nullOnDelete();
            $table->timestamp('priority_set_at')->nullable()->after('priority_set_by');
        });
    }

    public function down(): void
    {
        Schema::table('visits', function (Blueprint $table) {
            $table->dropConstrainedForeignId('priority_set_by');
            $table->dropColumn(['priority', 'priority_note', 'priority_set_at']);
        });
    }
};
