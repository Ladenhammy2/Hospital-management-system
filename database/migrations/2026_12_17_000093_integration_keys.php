<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A-10/V-13 — integration keys: machine credentials kept SEPARATE
 *  from human users. Each key is pinned to one scope (least
 *  privilege — a lab analyzer key writes lab_analyzer_messages and
 *  nothing else) and one branch; the secret itself is only ever
 *  stored as a SHA-256 hash. `expires_at`/`revoked_at` are the
 *  rotation + retirement machinery — rotating a key is minting a
 *  successor and revoking the old one.
 *  The first scope is 'lab_analyzer' (B6.10 ingest); PACS/SMS/
 *  payment/DHIS2 integrations get their own scope values when they
 *  land — one table serves them all. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integration_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('branch_id')->constrained('branches');
            $table->string('name', 80);                     // e.g. 'cobas-6000-hematology'
            $table->string('scope', 40);                    // 'lab_analyzer', …
            $table->string('token_hash', 64)->unique();     // sha256 of the bearer token
            $table->string('token_hint', 8);                // first chars, for identification
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['scope', 'revoked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('integration_keys');
    }
};
