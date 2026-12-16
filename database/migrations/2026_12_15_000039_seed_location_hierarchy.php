<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // South Sudan administrative hierarchy under the seeded 'ss'
        // country row: 10 states + a county each + Juba's payam, so
        // cascading dropdowns have real depth below country level.
        $companyId = DB::table('companies')->where('code', 'HQ')->value('id');
        $ss = DB::table('locations')
            ->where('company_id', $companyId)->where('code', 'ss')->where('level', 'country')
            ->value('id');

        if (! $ss) {
            return;
        }

        $states = [
            ['ss-ce', 'Central Equatoria', 'Juba County'],
            ['ss-ee', 'Eastern Equatoria', 'Torit County'],
            ['ss-we', 'Western Equatoria', 'Yambio County'],
            ['ss-jg', 'Jonglei', 'Bor County'],
            ['ss-un', 'Unity', 'Rubkona County'],
            ['ss-nu', 'Upper Nile', 'Malakal County'],
            ['ss-lk', 'Lakes', 'Rumbek East County'],
            ['ss-wp', 'Warrap', 'Gogrial East County'],
            ['ss-wb', 'Western Bahr el Ghazal', 'Wau County'],
            ['ss-nb', 'Northern Bahr el Ghazal', 'Aweil East County'],
        ];

        $order = (DB::table('locations')->where('company_id', $companyId)->max('display_order') ?? 0);

        $insert = function (string $code, string $name, string $level, ?int $parentId) use ($companyId, &$order) {
            if (DB::table('locations')->where('company_id', $companyId)->where('code', $code)->exists()) {
                return DB::table('locations')->where('company_id', $companyId)->where('code', $code)->value('id');
            }

            return DB::table('locations')->insertGetId([
                'company_id' => $companyId,
                'code' => $code,
                'name' => $name,
                'level' => $level,
                'parent_id' => $parentId,
                'display_order' => ++$order,
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        };

        $juba = null;
        foreach ($states as $i => [$code, $state, $county]) {
            $stateId = $insert($code, $state, 'state', $ss);
            $countyId = $insert($code.'-01', $county, 'county', $stateId);
            if ($code === 'ss-ce') {
                $juba = $countyId;
            }
        }

        $insert('ss-ce-01-01', 'Juba City', 'payam', $juba);
    }

    public function down(): void
    {
        $codes = ['ss-ce', 'ss-ee', 'ss-we', 'ss-jg', 'ss-un', 'ss-nu', 'ss-lk', 'ss-wp', 'ss-wb', 'ss-nb'];
        $codes = array_merge($codes, array_map(fn ($c) => $c.'-01', $codes), ['ss-ce-01-01']);

        DB::table('locations')->whereIn('code', $codes)->delete();
    }
};
