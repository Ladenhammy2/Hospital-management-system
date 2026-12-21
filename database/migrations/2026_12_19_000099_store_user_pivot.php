<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** I-9 — user↔store assignment. A stock user may act ONLY on stores
 *  they are assigned to (strict — no fallback): resolution picks the
 *  user's assigned pharmacy store in their branch, and every write
 *  path re-verifies membership in the service layer (K-4). Changes to
 *  the pivot are a privilege change — synced through A1.1 user edit
 *  and audited (Z-6). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'store_id']);
            $table->index('store_id', 'su_store_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_user');
    }
};
