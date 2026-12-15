<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('username', 30)->nullable()->unique()->after('name');
            $table->string('phone', 30)->nullable()->after('email');
            $table->foreignId('primary_role_id')->nullable()->after('branch_id')->constrained('roles')->nullOnDelete();
            $table->foreignId('default_branch_id')->nullable()->after('primary_role_id')->constrained('branches')->nullOnDelete();
            $table->string('status', 20)->default('active')->after('default_branch_id'); // active, locked, suspended, expired
            $table->date('valid_from')->nullable();
            $table->date('valid_to')->nullable();
            $table->boolean('must_change_password')->default(false);
            $table->timestamp('password_changed_at')->nullable();
            $table->unsignedSmallInteger('failed_attempts')->default(0);
            $table->timestamp('locked_until')->nullable();
            $table->text('mfa_secret')->nullable(); // encrypted cast
            $table->timestamp('mfa_enabled_at')->nullable();
            $table->text('mfa_recovery_codes')->nullable(); // encrypted cast, json
            $table->string('signature_path')->nullable();
            $table->timestamp('last_login_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('primary_role_id');
            $table->dropConstrainedForeignId('default_branch_id');
            $table->dropColumn([
                'username', 'phone', 'status', 'valid_from', 'valid_to',
                'must_change_password', 'password_changed_at', 'failed_attempts',
                'locked_until', 'mfa_secret', 'mfa_enabled_at', 'mfa_recovery_codes',
                'signature_path', 'last_login_at',
            ]);
        });
    }
};
