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

        User::updateOrCreate(
            ['email' => 'hamisimzamo309@gmail.com'],
            [
                'name' => 'System Admin',
                'password' => '12345678',
                'company_id' => $company->id,
                'branch_id' => $branch->id,
            ]
        );
    }
}
