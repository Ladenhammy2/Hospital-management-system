<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A1.10 — print templates: per-document-type letterhead furniture
 *  (logo toggle, header/footer lines, terms). A missing row means the
 *  print page renders exactly as before — configuration is additive. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('print_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('document_type', 60);
            $table->boolean('show_logo')->default(true);
            $table->string('header_line')->nullable();
            $table->string('footer_line')->nullable();
            $table->text('terms_text')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'document_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('print_templates');
    }
};
