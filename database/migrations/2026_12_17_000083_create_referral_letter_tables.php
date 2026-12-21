<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** B5.10 — referral letters issued from the consultation.
 *   A5.14 referral_reasons  — the standardized reason vocabulary
 *                             ("Specialist opinion", "Investigation
 *                             unavailable"…); the letter links it via
 *                             referral_reason_id, the free-text reason
 *                             stays for detail.
 *   referrals columns added — `encounter_id` anchors the letter on the
 *                             encounter (D-2), `referral_reason_id`
 *                             links the catalogue row, and
 *                             `diagnosis_snapshot` freezes the dx list
 *                             the letter carried at send time (a sent
 *                             document must reprint identically). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('referral_reasons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->string('code', 30);
            $table->string('name', 100);
            $table->string('description', 1000)->nullable();
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            $table->unique(['company_id', 'name']);
        });

        Schema::create('referral_reason_branch', function (Blueprint $table) {
            $table->id();
            $table->foreignId('referral_reason_id')->constrained('referral_reasons')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['referral_reason_id', 'branch_id']);
        });

        Schema::table('referrals', function (Blueprint $table) {
            $table->foreignId('encounter_id')->nullable()->after('visit_id')
                ->constrained('encounters')->nullOnDelete();
            $table->foreignId('referral_reason_id')->nullable()->after('reason')
                ->constrained('referral_reasons')->nullOnDelete();
            $table->json('diagnosis_snapshot')->nullable()->after('clinical_summary');
        });
    }

    public function down(): void
    {
        Schema::table('referrals', function (Blueprint $table) {
            $table->dropConstrainedForeignId('encounter_id');
            $table->dropConstrainedForeignId('referral_reason_id');
            $table->dropColumn('diagnosis_snapshot');
        });
        Schema::dropIfExists('referral_reason_branch');
        Schema::dropIfExists('referral_reasons');
    }
};
