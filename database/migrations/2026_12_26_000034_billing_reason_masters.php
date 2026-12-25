<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A9.9 / A9.10 / A9.16 — billing reason masters feeding the free-text
 *  `reason` columns on invoice_discounts and refunds (I-5: every money
 *  movement carries a master reason). Consumers snapshot the reason
 *  NAME (D-8) — later renames never rewrite history. `requires_approval`
 *  on waiver reasons marks the reasons that must always ride the Z-4
 *  approval flow if a fast path ever exists (all discounts/waivers are
 *  two-person-approved today — the flag is forward config, not a
 *  bypass). */
return new class extends Migration
{
    private const SHARED = ['discount_types', 'waiver_reasons', 'refund_reasons'];

    public function up(): void
    {
        foreach (static::SHARED as $table) {
            Schema::create($table, function (Blueprint $t) use ($table) {
                $t->id();
                $t->foreignId('company_id')->constrained()->cascadeOnDelete();
                $t->string('code', 40);
                $t->string('name');
                $t->string('description')->nullable();
                if ($table === 'waiver_reasons') {
                    $t->boolean('requires_approval')->default(true);
                }
                $t->unsignedInteger('display_order')->default(0);
                $t->boolean('active')->default(true);
                $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamps();
                $t->softDeletes();
                $t->unique(['company_id', 'code']);
                $t->index(['company_id', 'name']);
            });

            Schema::create("{$table}_branch", function (Blueprint $t) use ($table) {
                $t->id();
                $t->foreignId($this->fkName($table))->constrained($table)->cascadeOnDelete();
                $t->foreignId('branch_id')->constrained()->cascadeOnDelete();
                $t->timestamps();
                $t->unique([$this->fkName($table), 'branch_id']);
            });
        }
    }

    public function down(): void
    {
        foreach (static::SHARED as $table) {
            Schema::dropIfExists("{$table}_branch");
            Schema::dropIfExists($table);
        }
    }

    private function fkName(string $table): string
    {
        return match ($table) {
            'discount_types' => 'discount_type_id',
            'waiver_reasons' => 'waiver_reason_id',
            'refund_reasons' => 'refund_reason_id',
        };
    }
};
