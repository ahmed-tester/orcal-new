<?php

namespace Tests\Feature;

use App\Enums\UserType;
use App\Filament\Pages\ManageSettings;
use App\Filament\Pages\ManageTranslations;
use App\Filament\Pages\NavigationOrderPage;
use App\Filament\Resources\AttendanceDevices\AttendanceDeviceResource;
use App\Filament\Resources\Mail\MailExclusionKeywords\MailExclusionKeywordResource;
use App\Filament\Resources\Mail\MailImportanceKeywords\MailImportanceKeywordResource;
use App\Models\User;
use App\Services\Mail\MailAccessService;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SettingsSystemToolsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite']);
        config(['database.connections.sqlite.database' => ':memory:']);
        DB::purge();
        DB::reconnect('sqlite');

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('status')->default('active');
            $table->string('user_type')->default(UserType::SAUDI_EMPLOYEE->value);
            $table->foreignId('company_id')->nullable();
            $table->foreignId('branch_id')->nullable();
            $table->timestamps();
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->string('group')->nullable();
            $table->string('label')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('trade_name')->nullable();
            $table->timestamps();
        });

        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->foreignId('company_id')->nullable();
            $table->foreignId('branch_id')->nullable();
            $table->foreignId('department_id')->nullable();
            $table->string('status')->default('active');
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('owners', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->timestamps();
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });

        Schema::create('model_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });

        Schema::create('model_has_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });

        Schema::create('role_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Filament::setCurrentPanel('admin');
    }

    public function test_translations_navigation_order_and_log_viewer_are_hidden_from_sidebar(): void
    {
        $this->assertFalse(ManageTranslations::shouldRegisterNavigation());
        $this->assertFalse(NavigationOrderPage::shouldRegisterNavigation());
        $this->assertFalse(AttendanceDeviceResource::shouldRegisterNavigation());

        $navigationItems = Filament::getPanel('admin')->getNavigationItems();
        $keys = array_map(fn ($item) => $item->getKey(), $navigationItems);

        $this->assertNotContains('system_logs', $keys);
    }

    public function test_super_admin_sees_system_tools_cards_in_manage_settings(): void
    {
        $superAdminRole = Role::create(['name' => 'Super Admin', 'guard_name' => 'web']);
        $admin = User::create([
            'name' => 'Admin User',
            'email' => 'admin@example.test',
            'password' => bcrypt('password'),
            'user_type' => UserType::ADMIN,
            'status' => 'active',
        ]);
        $admin->assignRole($superAdminRole);

        $this->actingAs($admin);

        $component = Livewire::test(ManageSettings::class)
            ->assertSuccessful()
            ->assertSee(__('settings.manage.system_tools.tab_label'))
            ->assertSee(__('settings.manage.system_tools.translations.title'))
            ->assertSee(__('settings.manage.system_tools.navigation_order.title'))
            ->assertSee(__('settings.manage.system_tools.attendance_devices.title'))
            ->assertSee(ManageTranslations::getUrl())
            ->assertSee(NavigationOrderPage::getUrl())
            ->assertSee(AttendanceDeviceResource::getUrl('index'));

        if (Route::has('log-viewer.index')) {
            $component
                ->assertSee(__('settings.manage.system_tools.log_viewer.title'))
                ->assertSee(route('log-viewer.index'));
        }
    }

    public function test_user_with_only_manage_translations_permission_can_access_translations_card_only(): void
    {
        $permission = Permission::create(['name' => 'manage_translations', 'guard_name' => 'web']);
        $user = User::create([
            'name' => 'Translator User',
            'email' => 'translator@example.test',
            'password' => bcrypt('password'),
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);
        $user->givePermissionTo($permission);

        $this->actingAs($user);

        $this->assertTrue(ManageSettings::canAccess());
        $this->assertFalse(ManageSettings::canAccessGeneralSettings());
        $this->assertFalse(ManageSettings::canAccessLogViewer());

        Livewire::test(ManageSettings::class)
            ->assertSuccessful()
            ->assertSee(__('settings.manage.system_tools.translations.button'))
            ->assertSee(ManageTranslations::getUrl())
            ->assertDontSee(__('settings.manage.system_tools.navigation_order.button'))
            ->assertDontSee(NavigationOrderPage::getUrl())
            ->assertDontSee(__('settings.manage.system_tools.log_viewer.button'));
    }

    public function test_mail_keyword_resources_are_hidden_from_sidebar_and_accessible_from_mail_settings(): void
    {
        $this->assertFalse(MailImportanceKeywordResource::shouldRegisterNavigation());
        $this->assertFalse(MailExclusionKeywordResource::shouldRegisterNavigation());

        $superAdminRole = Role::create(['name' => 'Super Admin', 'guard_name' => 'web']);
        $admin = User::create([
            'name' => 'Mail Admin',
            'email' => 'mail-admin@example.test',
            'password' => bcrypt('password'),
            'user_type' => UserType::ADMIN,
            'status' => 'active',
        ]);
        $admin->assignRole($superAdminRole);

        $this->actingAs($admin);

        Livewire::test(ManageSettings::class)
            ->assertSuccessful()
            ->assertSee(__('mail_inbox.settings.keywords_section'))
            ->assertSee(__('mail_inbox.settings.open_importance_keywords'))
            ->assertSee(__('mail_inbox.settings.open_exclusion_keywords'))
            ->assertSee(MailImportanceKeywordResource::getUrl('index'))
            ->assertSee(MailExclusionKeywordResource::getUrl('index'));
    }

    public function test_user_with_only_manage_mail_rules_permission_sees_keyword_cards_without_admin_mail_settings(): void
    {
        $permission = Permission::create(['name' => MailAccessService::PERM_MANAGE_RULES, 'guard_name' => 'web']);
        $user = User::create([
            'name' => 'Mail Rules User',
            'email' => 'mail-rules@example.test',
            'password' => bcrypt('password'),
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);
        $user->givePermissionTo($permission);

        $this->actingAs($user);

        $this->assertTrue(ManageSettings::canAccess());
        $this->assertTrue(ManageSettings::canAccessMailTab());
        $this->assertFalse(ManageSettings::canAccessGeneralSettings());

        Livewire::test(ManageSettings::class)
            ->assertSuccessful()
            ->assertSee(__('mail_inbox.settings.open_importance_keywords'))
            ->assertSee(__('mail_inbox.settings.open_exclusion_keywords'))
            ->assertSee(MailImportanceKeywordResource::getUrl('index'))
            ->assertSee(MailExclusionKeywordResource::getUrl('index'))
            ->assertDontSee(__('mail_inbox.settings.mail_gemini_model'));
    }

    public function test_user_with_only_view_any_attendance_device_permission_can_access_attendance_devices_card_only(): void
    {
        $permission = Permission::create(['name' => 'view_any_attendance_device', 'guard_name' => 'web']);
        $companyId = DB::table('companies')->insertGetId(['trade_name' => 'Biometric Co']);
        $user = User::create([
            'name' => 'Biometric User',
            'email' => 'biometric@example.test',
            'password' => bcrypt('password'),
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);
        DB::table('employees')->insert([
            'user_id' => $user->id,
            'company_id' => $companyId,
            'status' => 'active',
        ]);
        $user->givePermissionTo($permission);

        $this->actingAs($user);

        $this->assertTrue(ManageSettings::canAccess());
        $this->assertFalse(ManageSettings::canAccessGeneralSettings());
        $this->assertFalse(ManageSettings::canAccessLogViewer());

        Livewire::test(ManageSettings::class)
            ->assertSuccessful()
            ->assertSee(__('settings.manage.system_tools.attendance_devices.button'))
            ->assertSee(AttendanceDeviceResource::getUrl('index'))
            ->assertDontSee(__('settings.manage.system_tools.translations.button'))
            ->assertDontSee(__('settings.manage.system_tools.navigation_order.button'))
            ->assertDontSee(__('settings.manage.system_tools.log_viewer.button'));
    }
}
