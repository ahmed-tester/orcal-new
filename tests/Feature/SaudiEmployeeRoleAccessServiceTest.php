<?php

namespace Tests\Feature;

use App\Enums\UserType;
use App\Models\Company;
use App\Models\Department;
use App\Models\User;
use App\Services\Employees\SaudiEmployeeRoleAccessService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SaudiEmployeeRoleAccessServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_manage_roles_and_permissions_respects_authorization(): void
    {
        Permission::firstOrCreate(['name' => 'update_admin', 'guard_name' => 'web']);
        $superAdminRole = Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);

        $superAdmin = User::factory()->create(['user_type' => UserType::ADMIN]);
        $superAdmin->assignRole($superAdminRole);

        $hrManager = User::factory()->create(['user_type' => UserType::SAUDI_EMPLOYEE]);
        $hrManager->givePermissionTo('update_admin');

        $regularEmployee = User::factory()->create(['user_type' => UserType::SAUDI_EMPLOYEE]);

        $this->assertTrue(SaudiEmployeeRoleAccessService::canManageRolesAndPermissions($superAdmin));
        $this->assertTrue(SaudiEmployeeRoleAccessService::canManageRolesAndPermissions($hrManager));
        $this->assertFalse(SaudiEmployeeRoleAccessService::canManageRolesAndPermissions($regularEmployee));
        $this->assertFalse(SaudiEmployeeRoleAccessService::canManageRolesAndPermissions(null));
    }

    public function test_sync_user_roles_and_permissions_separates_role_and_direct_permissions(): void
    {
        $p1 = Permission::firstOrCreate(['name' => 'view_any_saudi_employee', 'guard_name' => 'web']);
        $p2 = Permission::firstOrCreate(['name' => 'update_saudi_employee', 'guard_name' => 'web']);
        $p3 = Permission::firstOrCreate(['name' => 'view_any_leave', 'guard_name' => 'web']);

        $role = Role::firstOrCreate(['name' => 'HR Viewer', 'guard_name' => 'web']);
        $role->syncPermissions([$p1->name]);

        $user = User::factory()->create(['user_type' => UserType::SAUDI_EMPLOYEE]);

        // Assign role + extra direct permission p2 (and non-existent perm should be ignored)
        SaudiEmployeeRoleAccessService::syncUserRolesAndPermissions(
            $user,
            ['HR Viewer'],
            [$p1->name, $p2->name, 'non_existent_perm']
        );

        $user->refresh();
        $this->assertTrue($user->hasRole('HR Viewer'));
        $this->assertTrue($user->hasPermissionTo($p1->name));
        $this->assertTrue($user->hasPermissionTo($p2->name));
        $this->assertSame([$p2->name], $user->getDirectPermissions()->pluck('name')->all());

        // Resetting to role defaults clears direct permissions
        SaudiEmployeeRoleAccessService::syncUserRolesAndPermissions(
            $user,
            ['HR Viewer'],
            [$p1->name]
        );

        $user->refresh();
        $this->assertSame([], $user->getDirectPermissions()->pluck('name')->all());
        $this->assertTrue($user->hasPermissionTo($p1->name));
        $this->assertFalse($user->hasPermissionTo($p3->name));
    }

    public function test_department_hierarchy_and_companies_helpers_work_together(): void
    {
        $company = Company::create([
            'trade_name' => 'شركة الاختبار',
            'status' => 'active',
        ]);

        $root = Department::create([
            'name' => 'إدارة المجموعة',
            'is_global' => true,
            'status' => 'active',
        ]);

        $main = Department::create([
            'name' => 'الموارد البشرية',
            'parent_id' => $root->id,
            'is_global' => true,
            'status' => 'active',
        ]);

        $sub = Department::create([
            'name' => 'شؤون الموظفين',
            'parent_id' => $main->id,
            'company_id' => $company->id,
            'is_global' => false,
            'status' => 'active',
        ]);
        $sub->companies()->sync([$company->id]);

        // Legacy unclassified local & shared roots (and their children) must be excluded from main options
        $legacyLocalRoot = Department::create([
            'name' => 'قسم محلي قديم',
            'company_id' => $company->id,
            'is_global' => false,
            'status' => 'active',
        ]);
        $legacyLocalRoot->companies()->sync([$company->id]);

        $legacySharedRoot = Department::create([
            'name' => 'قسم مشترك قديم',
            'is_global' => true,
            'status' => 'active',
        ]);
        $legacySharedRoot->companies()->sync([$company->id]);

        $legacyChild = Department::withoutEvents(function () use ($legacyLocalRoot, $company): Department {
            return Department::create([
                'name' => 'تابع لقسم قديم',
                'parent_id' => $legacyLocalRoot->id,
                'company_id' => $company->id,
                'is_global' => false,
                'status' => 'active',
                'department_code' => 'DEP-LEG-2',
            ]);
        });

        $adminOptions = SaudiEmployeeRoleAccessService::getAdministrationOptions();
        $this->assertSame([$root->id => 'إدارة المجموعة'], $adminOptions);

        $layer2Options = SaudiEmployeeRoleAccessService::getLayer2MainDepartmentOptions($root->id);
        $this->assertSame([$main->id => 'الموارد البشرية'], $layer2Options);

        $allLayer2Options = SaudiEmployeeRoleAccessService::getLayer2MainDepartmentOptions();
        $this->assertSame([$main->id => 'إدارة المجموعة / الموارد البشرية'], $allLayer2Options);

        $mainOptions = SaudiEmployeeRoleAccessService::getMainDepartmentOptions();
        $this->assertArrayHasKey($root->id, $mainOptions);
        $this->assertArrayHasKey($main->id, $mainOptions);
        $this->assertArrayNotHasKey($sub->id, $mainOptions);
        $this->assertArrayNotHasKey($legacyLocalRoot->id, $mainOptions);
        $this->assertArrayNotHasKey($legacySharedRoot->id, $mainOptions);
        $this->assertArrayNotHasKey($legacyChild->id, $mainOptions);

        $emptyMain = Department::create([
            'name' => 'قسم رئيسي بلا فروع',
            'parent_id' => $root->id,
            'is_global' => true,
            'status' => 'active',
        ]);

        $subOptions = SaudiEmployeeRoleAccessService::getSubDepartmentOptions($main->id, $root->id);
        $this->assertSame([$sub->id => 'شؤون الموظفين'], $subOptions);

        $this->assertSame([], SaudiEmployeeRoleAccessService::getSubDepartmentOptions($emptyMain->id, $root->id));
        $this->assertSame(
            [$sub->id => 'الموارد البشرية / شؤون الموظفين'],
            SaudiEmployeeRoleAccessService::getSubDepartmentOptions(null, $root->id)
        );
        $this->assertSame(
            [$sub->id => 'إدارة المجموعة / الموارد البشرية / شؤون الموظفين'],
            SaudiEmployeeRoleAccessService::getSubDepartmentOptions()
        );

        $this->assertSame($main->id, SaudiEmployeeRoleAccessService::resolveMainDepartmentId($sub->id));
        $this->assertSame(
            ['administration_id' => $root->id, 'main_department_id' => $main->id],
            SaudiEmployeeRoleAccessService::resolveHierarchySelection($sub->id)
        );
        $this->assertSame(
            ['administration_id' => $root->id, 'main_department_id' => $main->id],
            SaudiEmployeeRoleAccessService::resolveHierarchySelection($main->id)
        );
        $this->assertSame(
            ['administration_id' => $root->id, 'main_department_id' => null],
            SaudiEmployeeRoleAccessService::resolveHierarchySelection($root->id)
        );

        $compInfo = SaudiEmployeeRoleAccessService::getDepartmentCompaniesInfo($sub->id);
        $this->assertFalse($compInfo['is_global']);
        $this->assertSame(['شركة الاختبار'], $compInfo['names']);
    }

    public function test_update_role_from_quick_edit_updates_name_and_permissions(): void
    {
        $p1 = Permission::firstOrCreate(['name' => 'view_any_saudi_employee', 'guard_name' => 'web']);
        $p2 = Permission::firstOrCreate(['name' => 'update_saudi_employee', 'guard_name' => 'web']);

        $role = Role::firstOrCreate(['name' => 'Old Role', 'guard_name' => 'web']);
        $role->syncPermissions([$p1->name]);
        Role::firstOrCreate(['name' => 'Existing Role', 'guard_name' => 'web']);

        $updated = SaudiEmployeeRoleAccessService::updateRoleFromQuickEdit(
            'Old Role',
            '  Renamed Role  ',
            [$p2->name, 'non_existent_perm']
        );

        $this->assertSame('Renamed Role', $updated->name);
        $this->assertSame([$p2->name], $updated->permissions()->pluck('name')->all());

        $this->expectException(ValidationException::class);
        SaudiEmployeeRoleAccessService::updateRoleFromQuickEdit(
            'Renamed Role',
            'Existing Role',
            [$p2->name]
        );
    }

    public function test_update_role_from_quick_edit_requires_update_role_permission(): void
    {
        Permission::firstOrCreate(['name' => 'view_any_role', 'guard_name' => 'web']);
        Permission::firstOrCreate(['name' => 'update_role', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'Cashier', 'guard_name' => 'web']);

        $viewerOnly = User::factory()->create(['user_type' => UserType::SAUDI_EMPLOYEE]);
        $viewerOnly->givePermissionTo('view_any_role');

        $editor = User::factory()->create(['user_type' => UserType::SAUDI_EMPLOYEE]);
        $editor->givePermissionTo('update_role');

        $this->assertFalse(SaudiEmployeeRoleAccessService::canUpdateSystemRole($viewerOnly));
        $this->assertTrue(SaudiEmployeeRoleAccessService::canUpdateSystemRole($editor));

        $this->actingAs($viewerOnly);
        $this->expectException(AuthorizationException::class);
        SaudiEmployeeRoleAccessService::updateRoleFromQuickEdit('Cashier', 'Updated Cashier', []);
    }
}
