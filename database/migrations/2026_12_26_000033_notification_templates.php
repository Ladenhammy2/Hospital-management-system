<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A1.8 — notification templates: per-key message text with
 *  {{merge_field}} substitution. Consumers resolve a template by key
 *  and fall back to their built-in wording when none is configured.
 *  `body` on appointment_reminders holds the rendered message queued
 *  for the (future) SMS gateway. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('template_key', 60);
            $table->string('channel', 20);
            $table->string('subject')->nullable();
            $table->text('body');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'template_key']);
        });

        Schema::table('appointment_reminders', function (Blueprint $table) {
            $table->text('body')->nullable()->after('phone');
        });
    }

    public function down(): void
    {
        Schema::table('appointment_reminders', function (Blueprint $table) {
            $table->dropColumn('body');
        });
        Schema::dropIfExists('notification_templates');
    }
};
