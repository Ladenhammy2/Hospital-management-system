<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A1.5 — read-only login/session log.
        Schema::create('login_audits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('username_typed'); // as entered, even on failure
            $table->timestamp('login_at')->nullable();
            $table->timestamp('logout_at')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent')->nullable();
            $table->string('result', 30); // success, wrong_password, locked, expired, disabled, mfa_pending
            $table->string('session_id', 120)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['user_id', 'login_at']);
            $table->index('result');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('login_audits');
    }
};
