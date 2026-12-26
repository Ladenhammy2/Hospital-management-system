<?php

namespace Tests\Feature\Laboratory;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class A6PageTest extends TestCase
{
    use RefreshDatabase;

    public function test_lab_analyzers_page_renders(): void
    {
        $company = Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $user = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $user->forceFill(['company_id' => $company->id, 'branch_id' => $branch->id])->save();

        $role = new Role;
        $role->forceFill(['name' => 'T', 'data_scope' => 'facility', 'company_id' => $company->id])->save();
        RolePermission::create(array_merge(['role_id' => $role->id, 'page_key' => 'A6.10'],
            collect(['view','create','edit','void','approve','export'])->mapWithKeys(fn($c)=>['can_'.$c=>true])->all()));
        RolePermission::create(array_merge(['role_id' => $role->id, 'page_key' => 'A6.11'],
            collect(['view','create','edit','void','approve','export'])->mapWithKeys(fn($c)=>['can_'.$c=>true])->all()));
        $user->forceFill(['primary_role_id' => $role->id])->save();

        $r = $this->actingAs($user)->get('/masters/lab-analyzers');
        $r->assertOk();
        $r->assertInertia(fn ($p) => $p->component('Masters/LabAnalyzers'));
    }
}
