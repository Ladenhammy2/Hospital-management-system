<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Suspicious-behaviour alerts: lockouts, tampering, privilege changes,
        // after-hours access, mass record viewing, large exports.
        Schema::create('security_alerts', function (Blueprint $table) {
            $table->id();
            $table->string('type', 60);
            $table->string('severity', 10)->default('medium'); // low, medium, high, critical
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('subject_type', 120)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('message');
            $table->json('context')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('status', 20)->default('open'); // open, acknowledged, resolved
            $table->foreignId('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'severity']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('security_alerts');
    }
};
