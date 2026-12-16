<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// Backfills the referrers.specialty TODO from migration 000038: the
// free-text `specialty` column gains a real `specialty_id` link to the
// new A3.3 master. Text values are preserved verbatim; where a value
// matches no specialty yet, a top-level specialty is created in the
// same company so the link is real (code derived from the name).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('referrers', function (Blueprint $table) {
            $table->foreignId('specialty_id')->nullable()->after('specialty')
                ->constrained('specialties')->nullOnDelete();
        });

        DB::table('referrers')
            ->whereNotNull('specialty')->where('specialty', '!=', '')
            ->select('company_id', 'specialty')
            ->distinct()
            ->get()
            ->each(function ($row) {
                $code = 'SP-'.Str::upper(Str::limit(Str::slug($row->specialty, '-'), 20, ''));
                $id = DB::table('specialties')
                    ->where('company_id', $row->company_id)
                    ->where('name', $row->specialty)
                    ->value('id')
                    ?? DB::table('specialties')->insertGetId([
                        'company_id' => $row->company_id,
                        'code' => $code,
                        'name' => $row->specialty,
                        'level' => 'specialty',
                        'active' => true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                DB::table('referrers')
                    ->where('company_id', $row->company_id)
                    ->where('specialty', $row->specialty)
                    ->update(['specialty_id' => $id]);
            });
    }

    public function down(): void
    {
        Schema::table('referrers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('specialty_id');
        });
    }
};
