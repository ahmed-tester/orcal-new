<?php

namespace Tests\Feature;

use App\Enums\UserType;
use App\Filament\Resources\ViolationCategories\Pages\ListViolationCategories;
use App\Filament\Resources\ViolationCategories\ViolationCategoryResource;
use App\Filament\Resources\Violations\Pages\CreateViolation;
use App\Filament\Resources\Violations\Pages\EditViolation;
use App\Filament\Resources\Violations\Pages\ListViolations;
use App\Filament\Resources\Violations\Pages\ViolationsSummary;
use App\Filament\Resources\ViolationTypes\Pages\ListViolationTypes;
use App\Filament\Resources\ViolationTypes\ViolationTypeResource;
use App\Models\Company;
use App\Models\User;
use App\Models\Violation;
use App\Models\ViolationCategory;
use App\Models\ViolationType;
use App\Services\Violations\ViolationClassificationService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ViolationClassificationQuickManageTest extends TestCase
{
    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite']);
        config(['database.connections.sqlite.database' => ':memory:']);
        DB::purge();
        DB::reconnect('sqlite');

        $this->setUpSchema();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        ViolationClassificationService::clearCache();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->company = Company::create([
            'trade_name' => 'شركة الاختبار',
            'commercial_registration_number' => '1010101010',
            'phone' => '0500000000',
            'address' => 'الرياض',
        ]);
    }

    private function setUpSchema(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password')->nullable();
            $table->rememberToken();
            $table->string('user_type')->default(UserType::SAUDI_EMPLOYEE->value);
            $table->string('status')->default('active');
            $table->timestamps();
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name')->default('web');
            $table->timestamps();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name')->default('web');
            $table->timestamps();
        });

        Schema::create('model_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->primary(['permission_id', 'model_id', 'model_type'], 'mhp_pk');
        });

        Schema::create('model_has_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->primary(['role_id', 'model_id', 'model_type'], 'mhr_pk');
        });

        Schema::create('role_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
            $table->primary(['permission_id', 'role_id'], 'rhp_pk');
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->string('group')->nullable();
            $table->timestamps();
        });

        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('company_number')->nullable();
            $table->string('trade_name')->nullable();
            $table->string('trade_name_en')->nullable();
            $table->string('commercial_registration_number')->nullable();
            $table->string('phone')->nullable();
            $table->string('address')->nullable();
            $table->string('status')->default('active');
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('departments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable();
            $table->foreignId('parent_id')->nullable();
            $table->string('name')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('company_department', function (Blueprint $table) {
            $table->id();
            $table->foreignId('department_id');
            $table->foreignId('company_id');
            $table->timestamps();
        });

        Schema::create('owners', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->foreignId('company_id');
        });

        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->foreignId('company_id')->nullable();
            $table->foreignId('branch_id')->nullable();
            $table->foreignId('department_id')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('violation_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('name_en')->nullable();
            $table->string('description')->nullable();
            $table->string('icon')->nullable();
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('violation_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('violation_category_id');
            $table->string('name');
            $table->string('name_en')->nullable();
            $table->string('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('violations', function (Blueprint $table) {
            $table->id();
            $table->string('violation_number')->nullable();
            $table->foreignId('company_id');
            $table->foreignId('violation_category_id');
            $table->foreignId('violation_type_id');
            $table->string('external_violation_number')->nullable();
            $table->date('violation_date');
            $table->string('issuing_authority');
            $table->decimal('violation_amount', 15, 2)->default(0);
            $table->text('description')->nullable();
            $table->string('attachment')->nullable();
            $table->date('correction_deadline')->nullable();
            $table->date('objection_deadline')->nullable();
            $table->date('grace_deadline')->nullable();
            $table->date('legal_deadline')->nullable();
            $table->date('admin_execution_date')->nullable();
            $table->string('stage')->default('correction');
            $table->string('payment_status')->default('pending');
            $table->decimal('paid_amount', 15, 2)->default(0);
            $table->decimal('remaining_amount', 15, 2)->default(0);
            $table->date('closure_date')->nullable();
            $table->foreignId('recorded_by')->nullable();
            $table->text('notes')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('violation_transactions', function (Blueprint $table) {
            $table->id();
            $table->string('voucher_number')->nullable();
            $table->date('transaction_date')->nullable();
            $table->foreignId('company_id')->nullable();
            $table->foreignId('violation_id')->nullable();
            $table->decimal('amount', 15, 2)->default(0);
            $table->string('type')->nullable();
            $table->timestamps();
        });
    }

    private function createSuperAdmin(): User
    {
        return User::factory()->create(['user_type' => UserType::SUPER_ADMIN, 'status' => 'active']);
    }

    private function createStaffWithPermissions(array $permissions): User
    {
        $user = User::factory()->create(['user_type' => UserType::SAUDI_EMPLOYEE, 'status' => 'active']);
        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
        $user->givePermissionTo($permissions);

        DB::table('employees')->insert([
            'user_id' => $user->id,
            'company_id' => $this->company->id,
            'status' => 'active',
        ]);

        return $user;
    }

    public function test_violation_category_and_type_resources_are_hidden_from_sidebar_with_quick_manage_routes_disabled(): void
    {
        $this->assertFalse(ViolationCategoryResource::shouldRegisterNavigation());
        $this->assertFalse(ViolationTypeResource::shouldRegisterNavigation());

        foreach ([ViolationCategoryResource::class, ViolationTypeResource::class] as $resource) {
            $this->assertSame(['index'], array_keys($resource::getPages()));
            $this->assertFalse(Route::has($resource::getRouteBaseName().'.create'));
            $this->assertFalse(Route::has($resource::getRouteBaseName().'.edit'));
        }

        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $summaryMethod = new \ReflectionMethod(ViolationsSummary::class, 'getHeaderActions');
        $summaryMethod->setAccessible(true);
        $summaryActionNames = array_map(
            fn ($action): string => $action->getName(),
            $summaryMethod->invoke(new ViolationsSummary),
        );

        $this->assertNotContains('manageViolationCategories', $summaryActionNames);
        $this->assertNotContains('manageViolationTypes', $summaryActionNames);

        Livewire::test(ListViolations::class)
            ->assertActionDoesNotExist('manageViolationCategories')
            ->assertActionDoesNotExist('manageViolationTypes');

        foreach ([ListViolationCategories::class, ListViolationTypes::class] as $page) {
            Livewire::test($page)
                ->assertActionVisible('export_pdf')
                ->assertTableActionDoesNotExist('delete')
                ->assertTableBulkActionDoesNotExist('delete');
        }
    }

    public function test_authorized_user_can_quick_create_and_edit_category_and_type_and_save_violation(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $component = Livewire::test(CreateViolation::class)
            ->assertActionHidden(TestAction::make('createOption')->schemaComponent('violation_type_id'))
            ->fillForm([
                'company_id' => $this->company->id,
                'external_violation_number' => 'EXT-900',
                'violation_date' => '2026-12-01',
                'issuing_authority' => 'الأمانة',
                'violation_amount' => 1500,
            ])
            ->mountAction(TestAction::make('createOption')->schemaComponent('violation_category_id'))
            ->setActionData([
                'name' => 'مخالفات بلدية',
                'sort_order' => -2,
                'description' => 'مخالفات الأمانة والبلديات',
                'is_active' => true,
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $category = ViolationCategory::where('name', 'مخالفات بلدية')->first();
        $this->assertNotNull($category);

        $component
            ->assertSet('data.violation_category_id', $category->id)
            ->assertSet('data.external_violation_number', 'EXT-900')
            ->assertSet('data.issuing_authority', 'الأمانة')
            ->mountAction(TestAction::make('edit_violation_category')->schemaComponent('violation_category_id'))
            ->setActionData([
                'name' => 'مخالفات بلدية محدثة',
                'description' => 'وصف محدث',
                'is_active' => true,
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertSet('data.violation_category_id', $category->id)
            ->mountAction(TestAction::make('createOption')->schemaComponent('violation_type_id'))
            ->setActionData([
                'name' => 'لوحة غير مرخصة',
                'sort_order' => -1,
                'is_active' => true,
                'description' => 'لوحة إعلانية بدون ترخيص',
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $type = ViolationType::where('name', 'لوحة غير مرخصة')->first();
        $this->assertNotNull($type);
        $this->assertSame($category->id, (int) $type->violation_category_id);

        $component
            ->assertSet('data.violation_type_id', $type->id)
            ->mountAction(TestAction::make('edit_violation_type')->schemaComponent('violation_type_id'))
            ->setActionData([
                'name' => 'لوحة إعلانية غير مرخصة',
                'is_active' => true,
                'description' => 'تحديث وصف النوع',
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertSet('data.violation_type_id', $type->id)
            ->assertSet('data.issuing_authority', 'الأمانة')
            ->call('create')
            ->assertHasNoFormErrors();

        $category->refresh();
        $type->refresh();
        $this->assertSame('مخالفات بلدية محدثة', $category->name);
        $this->assertSame(-2, (int) $category->sort_order);
        $this->assertSame('لوحة إعلانية غير مرخصة', $type->name);
        $this->assertSame(-1, (int) $type->sort_order);
        $this->assertSame($category->id, (int) $type->violation_category_id);

        $this->assertDatabaseHas('violations', [
            'company_id' => $this->company->id,
            'violation_category_id' => $category->id,
            'violation_type_id' => $type->id,
            'external_violation_number' => 'EXT-900',
            'issuing_authority' => 'الأمانة',
        ]);
    }

    public function test_switching_category_clears_type_and_mismatched_type_is_rejected_on_save(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $catA = ViolationCategory::create(['name' => 'قسم أ', 'is_active' => true, 'sort_order' => 1]);
        $catB = ViolationCategory::create(['name' => 'قسم ب', 'is_active' => true, 'sort_order' => 2]);
        $typeA = ViolationType::create(['violation_category_id' => $catA->id, 'name' => 'نوع أ', 'is_active' => true]);
        $typeB = ViolationType::create(['violation_category_id' => $catB->id, 'name' => 'نوع ب', 'is_active' => true]);

        Livewire::test(CreateViolation::class)
            ->set('data.violation_category_id', $catA->id)
            ->set('data.violation_type_id', $typeA->id)
            ->set('data.violation_category_id', $catB->id)
            ->assertSet('data.violation_type_id', null);

        Livewire::test(CreateViolation::class)
            ->fillForm([
                'company_id' => $this->company->id,
                'violation_category_id' => $catA->id,
                'violation_type_id' => $typeB->id,
                'violation_date' => '2026-12-01',
                'issuing_authority' => 'وزارة العمل',
                'violation_amount' => 500,
            ])
            ->call('create')
            ->assertHasFormErrors(['violation_type_id']);
    }

    public function test_quick_edit_type_cannot_reassign_parent_category_and_disabling_clears_on_create(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $catA = ViolationCategory::create(['name' => 'قسم أ', 'is_active' => true, 'sort_order' => 1]);
        $catB = ViolationCategory::create(['name' => 'قسم ب', 'is_active' => true, 'sort_order' => 2]);
        $type = ViolationType::create(['violation_category_id' => $catA->id, 'name' => 'نوع أ', 'is_active' => true]);

        ViolationClassificationService::updateType($type, [
            'violation_category_id' => $catB->id,
            'name' => 'نوع أ محدث',
            'is_active' => true,
        ]);

        $type->refresh();
        $this->assertSame($catA->id, (int) $type->violation_category_id);
        $this->assertSame('نوع أ محدث', $type->name);

        Livewire::test(CreateViolation::class)
            ->set('data.violation_category_id', $catA->id)
            ->set('data.violation_type_id', $type->id)
            ->mountAction(TestAction::make('edit_violation_type')->schemaComponent('violation_type_id'))
            ->setActionData([
                'name' => 'نوع أ معطل',
                'sort_order' => 0,
                'is_active' => false,
                'description' => '',
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertSet('data.violation_type_id', null);

        $type->refresh();
        $this->assertFalse($type->is_active);
    }

    public function test_existing_violation_retains_saved_inactive_category_and_type_on_edit(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $inactiveCategory = ViolationCategory::create(['name' => 'قسم مؤرشف', 'is_active' => false, 'sort_order' => 5]);
        $inactiveType = ViolationType::create([
            'violation_category_id' => $inactiveCategory->id,
            'name' => 'نوع مؤرشف',
            'is_active' => false,
            'sort_order' => 5,
        ]);

        $violation = Violation::create([
            'company_id' => $this->company->id,
            'violation_category_id' => $inactiveCategory->id,
            'violation_type_id' => $inactiveType->id,
            'violation_date' => '2026-11-01',
            'issuing_authority' => 'الدفاع المدني',
            'violation_amount' => 2000,
            'paid_amount' => 0,
            'remaining_amount' => 2000,
            'recorded_by' => $admin->id,
        ]);

        Livewire::test(EditViolation::class, ['record' => $violation->getRouteKey()])
            ->assertSet('data.violation_category_id', $inactiveCategory->id)
            ->assertSet('data.violation_type_id', $inactiveType->id)
            ->fillForm([
                'issuing_authority' => 'الدفاع المدني - محدث',
                'violation_category_id' => $inactiveCategory->id,
                'violation_type_id' => $inactiveType->id,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $violation->refresh();
        $this->assertSame('الدفاع المدني - محدث', $violation->issuing_authority);
        $this->assertSame($inactiveCategory->id, (int) $violation->violation_category_id);
        $this->assertSame($inactiveType->id, (int) $violation->violation_type_id);

        $otherCategory = ViolationCategory::create(['name' => 'قسم آخر']);
        $this->assertThrows(
            fn () => $inactiveType->update(['violation_category_id' => $otherCategory->id]),
            ValidationException::class,
        );
        $this->assertSame($inactiveCategory->id, (int) $inactiveType->fresh()->violation_category_id);
    }

    public function test_quick_management_requires_permission_to_write_the_hosting_violation(): void
    {
        $catalogPermissions = [
            'view_any_violation',
            'create_violation_category',
            'update_violation_category',
            'create_violation_type',
            'update_violation_type',
        ];
        $user = $this->createStaffWithPermissions($catalogPermissions);
        $this->actingAs($user);

        $category = ViolationCategory::create(['name' => 'قسم قائم', 'is_active' => true]);
        $type = ViolationType::create(['violation_category_id' => $category->id, 'name' => 'نوع قائم', 'is_active' => true]);
        $violation = Violation::create([
            'company_id' => $this->company->id,
            'violation_category_id' => $category->id,
            'violation_type_id' => $type->id,
            'violation_date' => '2026-11-01',
            'issuing_authority' => 'الأمانة',
            'violation_amount' => 100,
            'recorded_by' => $user->id,
        ]);

        $this->assertThrows(fn () => ViolationClassificationService::createCategory(['name' => 'قسم مرفوض']), AuthorizationException::class);
        $this->assertThrows(fn () => ViolationClassificationService::createType($category->id, ['name' => 'نوع مرفوض']), AuthorizationException::class);
        $this->assertThrows(fn () => ViolationClassificationService::updateCategory($category, ['name' => 'قسم مرفوض'], $violation), AuthorizationException::class);
        $this->assertThrows(fn () => ViolationClassificationService::updateType($type, ['name' => 'نوع مرفوض'], $violation), AuthorizationException::class);

        $user->givePermissionTo(Permission::findOrCreate('update_violation', 'web'));

        Livewire::test(EditViolation::class, ['record' => $violation->getRouteKey()])
            ->mountAction(TestAction::make('edit_violation_type')->schemaComponent('violation_type_id'))
            ->setActionData(['name' => 'نوع محدث'])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->mountAction(TestAction::make('createOption')->schemaComponent('violation_type_id'))
            ->setActionData(['name' => 'نوع جديد'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas('violation_types', ['id' => $type->id, 'name' => 'نوع محدث']);
        $this->assertDatabaseHas('violation_types', ['violation_category_id' => $category->id, 'name' => 'نوع جديد']);
    }

    public function test_category_and_type_permissions_are_enforced_independently(): void
    {
        $category = ViolationCategory::create(['name' => 'قسم قائم', 'is_active' => true, 'sort_order' => 1]);
        $type = ViolationType::create(['violation_category_id' => $category->id, 'name' => 'نوع قائم', 'is_active' => true]);

        $categoryOnlyUser = $this->createStaffWithPermissions([
            'view_any_violation',
            'create_violation',
            'create_violation_category',
            'update_violation_category',
        ]);
        $this->actingAs($categoryOnlyUser);

        Livewire::test(CreateViolation::class)
            ->set('data.violation_category_id', $category->id)
            ->set('data.violation_type_id', $type->id)
            ->assertActionVisible(TestAction::make('createOption')->schemaComponent('violation_category_id'))
            ->assertActionVisible(TestAction::make('edit_violation_category')->schemaComponent('violation_category_id'))
            ->assertActionHidden(TestAction::make('createOption')->schemaComponent('violation_type_id'))
            ->assertActionHidden(TestAction::make('edit_violation_type')->schemaComponent('violation_type_id'));

        $typeOnlyUser = $this->createStaffWithPermissions([
            'view_any_violation',
            'create_violation',
            'create_violation_type',
            'update_violation_type',
        ]);
        $this->actingAs($typeOnlyUser);

        Livewire::test(CreateViolation::class)
            ->set('data.violation_category_id', $category->id)
            ->set('data.violation_type_id', $type->id)
            ->assertActionHidden(TestAction::make('createOption')->schemaComponent('violation_category_id'))
            ->assertActionHidden(TestAction::make('edit_violation_category')->schemaComponent('violation_category_id'))
            ->assertActionVisible(TestAction::make('createOption')->schemaComponent('violation_type_id'))
            ->assertActionVisible(TestAction::make('edit_violation_type')->schemaComponent('violation_type_id'));

        $violationOnlyUser = $this->createStaffWithPermissions([
            'view_any_violation',
            'create_violation',
        ]);
        $this->actingAs($violationOnlyUser);

        Livewire::test(CreateViolation::class)
            ->set('data.violation_category_id', $category->id)
            ->set('data.violation_type_id', $type->id)
            ->assertActionHidden(TestAction::make('createOption')->schemaComponent('violation_category_id'))
            ->assertActionHidden(TestAction::make('edit_violation_category')->schemaComponent('violation_category_id'))
            ->assertActionHidden(TestAction::make('createOption')->schemaComponent('violation_type_id'))
            ->assertActionHidden(TestAction::make('edit_violation_type')->schemaComponent('violation_type_id'));

        try {
            ViolationClassificationService::createCategory(['name' => 'مرفوض']);
            $this->fail('Expected createCategory to throw AuthorizationException.');
        } catch (AuthorizationException) {
            $this->assertFalse(ViolationCategory::where('name', 'مرفوض')->exists());
        }

        $this->expectException(AuthorizationException::class);
        ViolationClassificationService::createType($category->id, ['name' => 'نوع مرفوض']);
    }
}
