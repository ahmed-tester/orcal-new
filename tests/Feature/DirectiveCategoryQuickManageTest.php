<?php

namespace Tests\Feature;

use App\Enums\UserType;
use App\Filament\Resources\DirectiveCategories\DirectiveCategoryResource;
use App\Filament\Resources\DirectiveCategories\Pages\ListDirectiveCategories;
use App\Filament\Resources\Directives\Pages\CreateDirective;
use App\Filament\Resources\Directives\Pages\EditDirective;
use App\Filament\Resources\Directives\Pages\ListDirectives;
use App\Filament\Resources\Directives\Pages\ViewDirective;
use App\Models\Directives\Directive;
use App\Models\Directives\DirectiveCategory;
use App\Models\User;
use App\Services\Directives\DirectiveCategoryService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class DirectiveCategoryQuickManageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite']);
        config(['database.connections.sqlite.database' => ':memory:']);
        DB::purge();
        DB::reconnect('sqlite');

        $this->setUpSchema();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        DirectiveCategoryService::clearCache();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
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

        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('trade_name')->nullable();
            $table->timestamps();
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable();
            $table->string('name')->nullable();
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

        Schema::create('directive_categories', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 64)->unique();
            $table->string('name_ar', 120);
            $table->string('name_en', 120);
            $table->string('color', 32)->default('info');
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('directives', function (Blueprint $table) {
            $table->id();
            $table->string('title', 255);
            $table->foreignId('category_id');
            $table->text('description');
            $table->string('target_type', 20)->default('all');
            $table->foreignId('created_by');
            $table->boolean('is_active')->default(true);
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('directive_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('directive_id');
            $table->foreignId('user_id');
            $table->foreignId('employee_id')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });
    }

    private function grantPermissions(User $user, array $permissions): void
    {
        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        $user->givePermissionTo($permissions);
    }

    private function staffMember(): User
    {
        $companyId = DB::table('companies')->insertGetId(['trade_name' => 'Test Company']);
        $user = User::factory()->create(['user_type' => UserType::SAUDI_EMPLOYEE, 'status' => 'active']);
        DB::table('employees')->insert([
            'user_id' => $user->id,
            'company_id' => $companyId,
        ]);

        return $user;
    }

    public function test_directive_category_resource_is_hidden_from_sidebar_navigation(): void
    {
        $this->assertFalse(DirectiveCategoryResource::shouldRegisterNavigation());
    }

    public function test_category_create_and_edit_are_only_exposed_in_the_directive_form(): void
    {
        $user = $this->staffMember();
        $this->grantPermissions($user, ['view_any_directive', 'view_any_directive_category']);
        $this->actingAs($user);

        $this->assertSame(['index'], array_keys(DirectiveCategoryResource::getPages()));
        Livewire::test(ListDirectives::class)
            ->assertActionDoesNotExist('manageDirectiveCategories');

        $category = DirectiveCategory::create(['name_ar' => 'تصنيف قائم']);
        $this->grantPermissions($user, ['create_directive_category', 'delete_directive_category']);

        Livewire::test(ListDirectiveCategories::class)
            ->assertActionDoesNotExist('create')
            ->assertTableActionDoesNotExist('edit', null, $category)
            ->assertTableActionHidden('delete', $category);

        $this->grantPermissions($user, ['update_directive_category']);
        Livewire::test(ListDirectiveCategories::class)
            ->assertTableActionVisible('delete', $category);
    }

    public function test_authorized_user_can_quick_create_edit_and_save_directive_preserving_form_data(): void
    {
        $user = $this->staffMember();
        $this->grantPermissions($user, [
            'view_any_directive',
            'create_directive',
            'create_directive_category',
            'update_directive_category',
        ]);
        $this->actingAs($user);

        $component = Livewire::test(CreateDirective::class)
            ->fillForm([
                'title' => 'تعميم ساعات العمل',
                'description' => 'يرجى الالتزام بمواعيد الحضور الرسمية.',
            ])
            ->mountAction(TestAction::make('createOption')->schemaComponent('category_id'))
            ->setActionData([
                'name_ar' => 'تعميمات إدارية',
                'color' => 'warning',
                'sort_order' => 2,
                'is_active' => true,
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $created = DirectiveCategory::where('name_ar', 'تعميمات إدارية')->first();
        $this->assertNotNull($created);
        $this->assertSame('warning', $created->color);
        $this->assertSame(2, $created->sort_order);
        $this->assertTrue($created->is_active);

        $component
            ->assertSet('data.category_id', $created->id)
            ->assertSet('data.title', 'تعميم ساعات العمل')
            ->assertSet('data.description', 'يرجى الالتزام بمواعيد الحضور الرسمية.')
            ->mountAction(TestAction::make('edit_directive_category')->schemaComponent('category_id'))
            ->assertActionDataSet([
                'name_ar' => 'تعميمات إدارية',
                'color' => 'warning',
                'sort_order' => 2,
                'is_active' => true,
            ])
            ->setActionData([
                'name_ar' => 'تعميمات إدارية محدثة',
                'color' => 'danger',
                'sort_order' => 1,
                'is_active' => true,
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertSet('data.category_id', $created->id)
            ->assertSet('data.title', 'تعميم ساعات العمل')
            ->call('create')
            ->assertHasNoFormErrors();

        $created->refresh();
        $this->assertSame('تعميمات إدارية محدثة', $created->name_ar);
        $this->assertSame('danger', $created->color);
        $this->assertSame(1, $created->sort_order);

        $this->assertDatabaseHas('directives', [
            'title' => 'تعميم ساعات العمل',
            'category_id' => $created->id,
            'created_by' => $user->id,
        ]);
    }

    public function test_disabling_selected_category_in_create_form_clears_selection_and_inactive_create_does_not_select(): void
    {
        $user = $this->staffMember();
        $this->grantPermissions($user, [
            'view_any_directive',
            'create_directive',
            'create_directive_category',
            'update_directive_category',
        ]);
        $this->actingAs($user);

        $active = DirectiveCategory::create([
            'name_ar' => 'تنبيه عاجل',
            'color' => 'danger',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        Livewire::test(CreateDirective::class)
            ->mountAction(TestAction::make('createOption')->schemaComponent('category_id'))
            ->setActionData([
                'name_ar' => 'تصنيف غير نشط',
                'color' => 'gray',
                'sort_order' => 5,
                'is_active' => false,
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertSet('data.category_id', null);

        $this->assertDatabaseHas('directive_categories', [
            'name_ar' => 'تصنيف غير نشط',
            'is_active' => false,
        ]);

        Livewire::test(CreateDirective::class)
            ->set('data.category_id', $active->id)
            ->mountAction(TestAction::make('edit_directive_category')->schemaComponent('category_id'))
            ->setActionData([
                'name_ar' => 'تنبيه عاجل',
                'color' => 'danger',
                'sort_order' => 1,
                'is_active' => false,
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertSet('data.category_id', null);

        $active->refresh();
        $this->assertFalse($active->is_active);
    }

    public function test_existing_directive_retains_saved_inactive_category_on_edit(): void
    {
        $user = $this->staffMember();
        $this->grantPermissions($user, [
            'view_any_directive',
            'update_directive',
            'update_directive_category',
        ]);
        $this->actingAs($user);

        $inactive = DirectiveCategory::create([
            'name_ar' => 'تصنيف مؤرشف',
            'color' => 'gray',
            'sort_order' => 10,
            'is_active' => false,
        ]);

        $directive = Directive::create([
            'title' => 'توجيه قديم',
            'category_id' => $inactive->id,
            'description' => 'وصف قديم',
            'target_type' => Directive::TARGET_ALL,
            'created_by' => $user->id,
            'is_active' => true,
        ]);

        Livewire::test(EditDirective::class, ['record' => $directive->getRouteKey()])
            ->assertSet('data.category_id', $inactive->id)
            ->fillForm([
                'title' => 'توجيه قديم محدث',
                'category_id' => $inactive->id,
                'description' => 'وصف محدث',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $directive->refresh();
        $this->assertSame('توجيه قديم محدث', $directive->title);
        $this->assertSame($inactive->id, $directive->category_id);
    }

    public function test_unauthorized_user_cannot_see_or_execute_category_quick_writes(): void
    {
        $user = $this->staffMember();
        $this->grantPermissions($user, [
            'view_any_directive',
            'create_directive',
            'update_directive',
        ]);
        $this->actingAs($user);

        $category = DirectiveCategory::create([
            'name_ar' => 'تصنيف عام',
            'color' => 'info',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        Livewire::test(CreateDirective::class)
            ->set('data.category_id', $category->id)
            ->assertActionHidden(TestAction::make('createOption')->schemaComponent('category_id'))
            ->assertActionHidden(TestAction::make('edit_directive_category')->schemaComponent('category_id'));

        try {
            DirectiveCategoryService::create(['name_ar' => 'غير مصرح']);
            $this->fail('Expected create to be rejected.');
        } catch (AuthorizationException) {
            $this->assertFalse(DirectiveCategory::where('name_ar', 'غير مصرح')->exists());
        }

        $this->expectException(AuthorizationException::class);
        DirectiveCategoryService::update($category, ['name_ar' => 'تعديل غير مصرح']);
    }

    public function test_category_permissions_alone_cannot_write_and_editing_a_directive_requires_its_own_permission(): void
    {
        $user = $this->staffMember();
        $creator = User::factory()->create(['user_type' => UserType::SAUDI_EMPLOYEE, 'status' => 'active']);
        $this->grantPermissions($user, ['view_any_directive', 'create_directive_category', 'update_directive_category']);
        $this->actingAs($user);

        $category = DirectiveCategory::create(['name_ar' => 'تصنيف سابق', 'is_active' => true]);
        $directive = Directive::create([
            'title' => 'توجيه قائم',
            'category_id' => $category->id,
            'description' => 'وصف التوجيه',
            'target_type' => Directive::TARGET_ALL,
            'created_by' => $creator->id,
        ]);
        $employeeId = DB::table('employees')->where('user_id', $user->id)->value('id');
        DB::table('directive_recipients')->insert([
            'directive_id' => $directive->id,
            'user_id' => $user->id,
            'employee_id' => $employeeId,
        ]);

        $this->assertThrows(fn () => DirectiveCategoryService::create(['name_ar' => 'تصنيف غير مصرح']), AuthorizationException::class);
        $this->assertThrows(fn () => DirectiveCategoryService::update($category, ['name_ar' => 'تعديل غير مصرح'], $directive), AuthorizationException::class);
        $this->assertSame('تصنيف سابق', $category->fresh()->name_ar);

        $this->grantPermissions($user, ['update_directive']);

        Livewire::test(ViewDirective::class, ['record' => $directive->getRouteKey()])
            ->assertActionHidden(TestAction::make('edit_directive_category')->schemaComponent('category_id'));

        Livewire::test(EditDirective::class, ['record' => $directive->getRouteKey()])
            ->mountAction(TestAction::make('edit_directive_category')->schemaComponent('category_id'))
            ->setActionData(['name_ar' => 'تصنيف محدث'])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->mountAction(TestAction::make('createOption')->schemaComponent('category_id'))
            ->setActionData(['name_ar' => 'تصنيف جديد', 'color' => 'info', 'is_active' => true])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas('directive_categories', ['id' => $category->id, 'name_ar' => 'تصنيف محدث']);
        $this->assertDatabaseHas('directive_categories', ['name_ar' => 'تصنيف جديد']);
    }

    public function test_options_respect_sort_order_and_active_flag_unless_included(): void
    {
        $second = DirectiveCategory::create([
            'name_ar' => 'ثاني',
            'color' => 'info',
            'sort_order' => 2,
            'is_active' => true,
        ]);
        $first = DirectiveCategory::create([
            'name_ar' => 'أول',
            'color' => 'success',
            'sort_order' => 1,
            'is_active' => true,
        ]);
        $inactive = DirectiveCategory::create([
            'name_ar' => 'معطل',
            'color' => 'gray',
            'sort_order' => 0,
            'is_active' => false,
        ]);

        $activeOptions = DirectiveCategory::options();
        $this->assertSame([$first->id, $second->id], array_keys($activeOptions));
        $this->assertArrayNotHasKey($inactive->id, $activeOptions);

        $withIncluded = DirectiveCategory::options(onlyActive: true, includeId: $inactive->id);
        $this->assertArrayHasKey($inactive->id, $withIncluded);

        $allOptions = DirectiveCategory::options(onlyActive: false);
        $this->assertSame([$inactive->id, $first->id, $second->id], array_keys($allOptions));
    }
}
