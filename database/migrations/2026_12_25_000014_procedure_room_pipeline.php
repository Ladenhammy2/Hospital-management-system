<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B4.6 — the procedure room's pipeline fields on
 *  procedure_order_items (mirrors imaging_order_items' slot set):
 *    room_id / scheduled_for / scheduled_by — the booked slot;
 *    started_by / started_at                — taken into the room;
 *    performed_by / performed_at / perform_note — C-9 performer
 *                                             stamp + the outcome the
 *                                             chart reads back;
 *    consent_obtained / consent_note / consent_by / consent_at —
 *    the room-side consent record for consent_required procedures
 *    (the desk-side analogue of lab's C-11 flags, captured at the
 *    room rather than at ordering). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('procedure_order_items', function (Blueprint $table) {
            $table->foreignId('room_id')->nullable()->after('anesthesia')
                ->constrained('rooms')->nullOnDelete();             // A2.4 bookable room
            $table->timestamp('scheduled_for')->nullable()->after('room_id');
            $table->foreignId('scheduled_by')->nullable()->after('scheduled_for')
                ->constrained('users')->nullOnDelete();
            $table->foreignId('started_by')->nullable()->after('scheduled_by')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable()->after('started_by');
            $table->foreignId('performed_by')->nullable()->after('started_at')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('performed_at')->nullable()->after('performed_by');
            $table->string('perform_note', 500)->nullable()->after('performed_at');
            $table->boolean('consent_obtained')->default(false)->after('perform_note');
            $table->string('consent_note', 300)->nullable()->after('consent_obtained');
            $table->foreignId('consent_by')->nullable()->after('consent_note')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('consent_at')->nullable()->after('consent_by');

            $table->index(['room_id', 'scheduled_for'], 'poi_room_slot_idx'); // overlap checks
            $table->index(['branch_id', 'status', 'scheduled_for'], 'poi_lane_idx'); // worklist lanes
        });
    }

    public function down(): void
    {
        Schema::table('procedure_order_items', function (Blueprint $table) {
            $table->dropIndex('poi_room_slot_idx');
            $table->dropIndex('poi_lane_idx');
            $table->dropConstrainedForeignId('room_id');
            $table->dropForeign(['scheduled_by']);
            $table->dropForeign(['started_by']);
            $table->dropForeign(['performed_by']);
            $table->dropForeign(['consent_by']);
            $table->dropColumn(['scheduled_for', 'scheduled_by', 'started_by', 'started_at',
                'performed_by', 'performed_at', 'perform_note',
                'consent_obtained', 'consent_note', 'consent_by', 'consent_at']);
        });
    }
};
