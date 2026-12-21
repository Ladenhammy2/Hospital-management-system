<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\DiagnosisCode;
use App\Support\TenantContext;
use Illuminate\Database\Seeder;

/** A5.1 — the full ICD-10 catalogue. Source file is the official WHO
 *  ICD-10 2019 release (incl. COVID-19 updates), "plain text tabular"
 *  (meta) file: icdcdn.who.int/icd10/meta/icd102019enMeta.zip →
 *  icd102019syst_codes.txt. Only rows flagged T (terminal/billable)
 *  are imported — N rows are 3-char group headers.
 *
 *  Loads ~10,600 codes via chunked upsert on (company_id, code):
 *  idempotent, and never overwrites `notifiable`/`active` on existing
 *  rows. The table also enforces unique (company_id, name) — the WHO
 *  file itself carries ~21 duplicate titles, so on any collision the
 *  new row is renamed "Name (CODE)" to keep every code importable. */
class DiagnosisCodeSeeder extends Seeder
{
    private const SOURCE = 'database/seeders/data/icd102019syst_codes.txt';
    private const CHUNK = 500;

    public function run(): void
    {
        $company = Company::firstOrCreate(['code' => 'HQ'], ['name' => 'Main Clinic', 'is_active' => true]);

        TenantContext::set($company->id, null);

        // Names already taken in this company (any code) — the
        // name-unique index makes these unavailable to other codes.
        $nameToCode = DiagnosisCode::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->pluck('code', 'name')
            ->all();

        $now = now();
        $rows = [];
        $order = 1;

        $flush = function () use (&$rows, $company) {
            if ($rows === []) {
                return;
            }
            DiagnosisCode::upsert(
                $rows,
                ['company_id', 'code'],
                ['name', 'description', 'updated_at'] // never touch notifiable/active on conflict
            );
            $rows = [];
        };

        $handle = fopen(base_path(self::SOURCE), 'rb');
        while (($line = fgets($handle)) !== false) {
            $f = explode(';', rtrim($line, "\r\n"));
            if (($f[1] ?? '') !== 'T') {
                continue; // group headers (A00.-) aren't codable
            }

            [$code, $name, $group] = [$f[5] ?? '', trim($f[8] ?? ''), trim($f[9] ?? '')];
            if ($code === '' || $name === '') {
                continue;
            }

            // unique(company_id, name): another code already holds it.
            if (isset($nameToCode[$name]) && $nameToCode[$name] !== $code) {
                $name = "{$name} ({$code})";
            }
            $nameToCode[$name] = $code;

            $rows[] = [
                'company_id' => $company->id,
                'code' => $code,
                'name' => $name,
                'description' => $group !== '' ? $group : null,
                'display_order' => $order++,
                'active' => true,
                'notifiable' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if (count($rows) >= self::CHUNK) {
                $flush();
            }
        }
        fclose($handle);
        $flush();
    }
}
