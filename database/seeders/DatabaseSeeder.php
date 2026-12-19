<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $company = Company::firstOrCreate(
            ['code' => 'HQ'],
            ['name' => 'Main Clinic', 'is_active' => true]
        );

        $branch = Branch::firstOrCreate(
            ['company_id' => $company->id, 'code' => 'MAIN'],
            ['name' => 'Main Branch', 'is_main' => true, 'is_active' => true]
        );

        // Dev seed password comes from env — never hard-code a real one.
        User::updateOrCreate(
            ['email' => 'hamisimzamo309@gmail.com'],
            [
                'name' => 'System Admin',
                'username' => 'sysadmin',
                'password' => env('ADMIN_SEED_PASSWORD', '12345678'),
                'company_id' => $company->id,
                'branch_id' => $branch->id,
            ]
        );

        $this->call(SecuritySeeder::class);
        $this->call(ClinicalCatalogueSeeder::class);
        $this->call(DiagnosisCodeSeeder::class);
        $this->call(SpecialtySeeder::class);
        $this->call(ProfessionalCouncilSeeder::class);
        $this->call(DesignationSeeder::class);
        $this->call(DepartmentSeeder::class);
        $this->call(ClinicSeeder::class);
        $this->call(CostCenterSeeder::class);
        $this->call(PharmacyReasonsSeeder::class);
        $this->call(PharmacyStoreSeeder::class);
    }
}
