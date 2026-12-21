<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Radiology phase-2 — the four documented deferrals:
 *
 *   imaging_modality_user — S-9's modality scoping (same shape as
 *      I-9's store_user): a radiology desk user acts only on studies
 *      of their assigned modalities. Synced through A1.1 user edit,
 *      audited (Z-6). The pivot being empty for a whole company =
 *      scoping unconfigured → unrestricted (documented, fails the
 *      same way the module ran before phase-2).
 *   imaging_rooms — room/resource booking: a modality-bound room the
 *      desk picks at schedule time; the service refuses overlapping
 *      slots on the same room.
 *   imaging_order_items += imaging_room_id — the booked resource —
 *      and the PACS half of B7.4: pacs_study_uid + pacs_url +
 *      pacs_linked_at, written by the integration endpoint (scope
 *      `pacs`) or a manual link action (B7.4 edit).
 *   imaging_contrast_checklists — the formal contrast pre-checklist
 *      (C-2 hardening): one row per order item on a contrast study —
 *      allergy / renal function / consent verified; `perform`
 *      refuses to run a contrast study without a completed one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('imaging_modality_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('imaging_modality_id')->constrained('imaging_modalities')->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'imaging_modality_id'], 'imu_user_modality_unique');
            $table->index('imaging_modality_id', 'imu_modality_idx');
        });

        // A7.6-style master: company-owned, facilities pivot narrows
        // which branches a room serves (empty = company-wide).
        Schema::create('imaging_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->string('code', 30);
            $table->string('name', 100);
            $table->string('description', 1000)->nullable();
            $table->foreignId('imaging_modality_id')->nullable()->constrained('imaging_modalities')->nullOnDelete();
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->unique(['company_id', 'name']);
        });

        Schema::create('imaging_room_branch', function (Blueprint $table) {
            $table->id();
            $table->foreignId('imaging_room_id')->constrained('imaging_rooms')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['imaging_room_id', 'branch_id'], 'imaging_room_branch_unique');
        });

        Schema::table('imaging_order_items', function (Blueprint $table) {
            $table->foreignId('imaging_room_id')->nullable()->after('scheduled_by')
                ->constrained('imaging_rooms')->nullOnDelete();
            $table->string('pacs_study_uid', 128)->nullable()->after('perform_note');
            $table->string('pacs_url', 500)->nullable()->after('pacs_study_uid');
            $table->timestamp('pacs_linked_at')->nullable()->after('pacs_url');
        });

        Schema::create('imaging_contrast_checklists', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('imaging_order_item_id')->constrained('imaging_order_items')->cascadeOnDelete();
            $table->boolean('allergy_checked')->default(false);       // contrast allergy history screened
            $table->boolean('renal_function_checked')->default(false); // eGFR/creatinine reviewed
            $table->boolean('consent_obtained')->default(false);       // contrast consent signed
            $table->string('notes', 500)->nullable();
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique('imaging_order_item_id', 'icc_item_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('imaging_contrast_checklists');
        Schema::table('imaging_order_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('imaging_room_id');
            $table->dropColumn(['pacs_study_uid', 'pacs_url', 'pacs_linked_at']);
        });
        Schema::dropIfExists('imaging_room_branch');
        Schema::dropIfExists('imaging_rooms');
        Schema::dropIfExists('imaging_modality_user');
    }
};
