<?php

namespace Tests\Feature;

use App\Enums\GeneralStatus;
use App\Enums\UserType;
use App\Filament\Pages\OrganizationDirectory;
use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Owners\OwnerResource;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Owner;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class OrganizationDirectoryTest extends TestCase
{
    use RefreshDatabase;

    public function createApplication()
    {
        $_ENV['DB_CONNECTION'] = 'sqlite';
        $_ENV['DB_DATABASE'] = ':memory:';
        $_SERVER['DB_CONNECTION'] = 'sqlite';
        $_SERVER['DB_DATABASE'] = ':memory:';

        return parent::createApplication();
    }

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function createSuperAdmin(): User
    {
        $role = Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'user_type' => UserType::SUPER_ADMIN,
            'status' => 'active',
        ]);
        $user->assignRole($role);

        return $user;
    }

    public function test_super_admin_sees_kpi_stats_and_directory_links(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $company = Company::create([
            'trade_name' => 'شركة الاختبار القابضة',
            'company_number' => 'COM-701',
            'commercial_registration_number' => '1010777888',
            'status' => GeneralStatus::ACTIVE->value,
        ]);

        Branch::create([
            'company_id' => $company->id,
            'name' => 'فرع الرياض',
            'status' => GeneralStatus::ACTIVE->value,
        ]);

        $ownerUser = User::factory()->create([
            'name' => 'أحمد الشريك',
            'user_type' => UserType::OWNER,
            'status' => 'active',
        ]);

        Owner::create([
            'user_id' => $ownerUser->id,
            'company_id' => $company->id,
            'ownership_percentage' => 50,
            'status' => GeneralStatus::ACTIVE->value,
        ]);

        app()->setLocale('ar');

        Livewire::test(OrganizationDirectory::class)
            ->assertSuccessful()
            ->assertSee(__('organization.directory.stats.total_companies'))
            ->assertSee(__('organization.directory.stats.active_companies'))
            ->assertSee(__('organization.directory.stats.total_owners'))
            ->assertSee(__('organization.directory.stats.active_owners'))
            ->assertSee(__('organization.directory.stats.branches_total', ['branches' => 1]))
            ->assertSee(__('organization.directory.stats.view_all_owners'))
            ->assertSeeHtml(CompanyResource::getUrl('index'))
            ->assertSeeHtml(CompanyResource::getUrl('create'))
            ->assertSeeHtml(OwnerResource::getUrl('index'))
            ->assertSeeHtml(OwnerResource::getUrl('create'))
            ->assertDontSeeHtml('org-dir-hub-grid')
            ->assertDontSee('شركة الاختبار القابضة')
            ->assertDontSee('أحمد الشريك');
    }

    public function test_create_company_only_user_does_not_see_stats_or_index_links(): void
    {
        $company = Company::create([
            'trade_name' => 'شركة سرية للاختبار',
            'company_number' => 'COM-909',
            'status' => GeneralStatus::ACTIVE->value,
        ]);

        $ownerUser = User::factory()->create([
            'name' => 'مالك محجوب',
            'user_type' => UserType::OWNER,
            'status' => 'active',
        ]);

        Owner::create([
            'user_id' => $ownerUser->id,
            'company_id' => $company->id,
            'ownership_percentage' => 40,
            'status' => GeneralStatus::ACTIVE->value,
        ]);

        $creator = User::factory()->create([
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);
        $creator->givePermissionTo(Permission::firstOrCreate([
            'name' => 'create_company',
            'guard_name' => 'web',
        ]));

        $this->actingAs($creator);
        app()->setLocale('ar');

        Livewire::test(OrganizationDirectory::class)
            ->assertSuccessful()
            ->assertSeeHtml(CompanyResource::getUrl('create'))
            ->assertDontSeeHtml('<div class="org-dir-stats-grid">')
            ->assertDontSee(__('organization.directory.stats.total_companies'))
            ->assertDontSeeHtml('org-dir-hub-grid')
            ->assertDontSee('شركة سرية للاختبار')
            ->assertDontSee('مالك محجوب')
            ->assertDontSeeHtml('href="'.CompanyResource::getUrl('index').'"')
            ->assertDontSeeHtml('href="'.OwnerResource::getUrl('index').'"')
            ->assertDontSeeHtml(OwnerResource::getUrl('create'));
    }
}
