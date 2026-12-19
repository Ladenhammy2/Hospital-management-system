<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Store;
use App\Support\TenantContext;
use Illuminate\Database\Seeder;

/** B8 foundation — the branch's dispensing store. One `pharmacy`
 *  store per branch (decision): `Store::pharmacyForBranch()` resolves
 *  it server-side on every dispense/stock call (S-2), and this seeder
 *  links it to the seeded MAIN branch via the `store_branch` pivot so
 *  it stays branch-scoped when more branches arrive (I-9 direction).
 *  `allow_negative` stays OFF — the I-3 guard is the default. */
class PharmacyStoreSeeder extends Seeder
{
    public function run(): void
    {
        $company = Company::firstOrCreate(['code' => 'HQ'], ['name' => 'Main Clinic', 'is_active' => true]);
        $branch = Branch::where('company_id', $company->id)->orderBy('id')->first()
            ?? Branch::firstOrCreate(['company_id' => $company->id, 'code' => 'MAIN'], ['name' => 'Main Branch']);

        TenantContext::set($company->id, $branch->id);

        // DatabaseSeeder runs under WithoutModelEvents — the BelongsToCompany
        // creating hook never fires, so company_id must be passed explicitly
        // (same convention as the reasons/masters seeders).
        $store = Store::firstOrCreate(
            ['company_id' => $company->id, 'code' => 'PHM'],
            [
                'name' => 'Pharmacy Store',
                'store_type' => 'pharmacy',
                'description' => 'Main dispensing store — one pharmacy store per branch.',
                'active' => true,
                'allow_negative' => false,
                'display_order' => 1,
            ]
        );

        // Keep it pharmacy-type on re-runs even if it was created as
        // something else — pharmacyForBranch filters on store_type.
        if ($store->store_type !== 'pharmacy') {
            $store->forceFill(['store_type' => 'pharmacy'])->save();
        }

        $store->facilities()->syncWithoutDetaching([$branch->id]);
    }
}
