<?php

namespace Tests\Feature;

use App\Enums\AnnualLeaveType;
use App\Enums\GeneralStatus;
use App\Enums\UserType;
use App\Filament\Resources\Leaves\Pages\CreateLeave;
use App\Filament\Resources\Leaves\Pages\LeavesSummary;
use App\Filament\Resources\Leaves\Pages\ListLeaves;
use App\Filament\Resources\LeaveTypes\LeaveTypeResource;
use App\Filament\Resources\LeaveTypes\Pages\EditLeaveType;
use App\Models\LeaveType;
use App\Models\User;
use App\Services\Leaves\LeaveBalanceService;
use App\Services\Leaves\LeaveTypeService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\Feature\Concerns\SetsUpLeaveTestSchema;
use Tests\TestCase;

class LeaveTypeQuickManageTest extends TestCase
{
    use SetsUpLeaveTestSchema;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpLeaveTestSchema();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_leave_type_resource_is_hidden_from_sidebar_navigation(): void
    {
        $this->assertFalse(LeaveTypeResource::shouldRegisterNavigation());
    }

    public function test_only_the_detailed_leaves_list_shows_manage_leave_types_when_authorized(): void
    {
        Permission::firstOrCreate(['name' => 'view_any_leave', 'guard_name' => 'web']);
        Permission::firstOrCreate(['name' => 'view_any_leave_type', 'guard_name' => 'web']);

        $staffWithoutTypePerm = User::factory()->create(['user_type' => UserType::SAUDI_EMPLOYEE]);
        $staffWithoutTypePerm->givePermissionTo('view_any_leave');

        $this->actingAs($staffWithoutTypePerm);
        Livewire::test(ListLeaves::class)
            ->assertActionHidden('manageLeaveTypes');

        $staffWithTypePerm = User::factory()->create(['user_type' => UserType::SAUDI_EMPLOYEE]);
        $staffWithTypePerm->givePermissionTo(['view_any_leave', 'view_any_leave_type']);

        $this->actingAs($staffWithTypePerm);
        Livewire::test(ListLeaves::class)
            ->assertActionVisible('manageLeaveTypes');
        Livewire::test(LeavesSummary::class)
            ->assertActionDoesNotExist('manageLeaveTypes');
    }

    public function test_manage_link_is_hidden_when_type_updates_are_allowed_but_the_index_is_forbidden(): void
    {
        foreach (['view_any_leave', 'update_leave_type'] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        $user = User::factory()->create(['user_type' => UserType::SAUDI_EMPLOYEE]);
        $user->givePermissionTo('update_leave_type');
        $this->actingAs($user);

        $this->assertFalse(LeaveTypeResource::canAccess());
        $this->assertFalse(LeaveTypeService::canManage());

        $user->givePermissionTo('view_any_leave');
        Livewire::test(ListLeaves::class)->assertActionVisible('manageLeaveTypes');
    }

    public function test_authorized_user_can_quick_create_and_edit_leave_type_from_create_leave_form(): void
    {
        foreach (['create_leave', 'view_any_leave', 'create_leave_type', 'update_leave_type'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }

        $admin = User::factory()->create(['user_type' => UserType::SAUDI_EMPLOYEE]);
        $admin->givePermissionTo(['create_leave', 'view_any_leave', 'create_leave_type', 'update_leave_type']);

        $this->actingAs($admin);

        $component = Livewire::test(CreateLeave::class)
            ->mountAction(TestAction::make('createOption')->schemaComponent('leave_type_id'))
            ->setActionData([
                'name' => 'إجازة دراسية',
                'annual_balance' => 10,
                'status' => 'active',
                'is_paid' => false,
                'requires_approval' => true,
            ])
            ->callMountedAction();

        $created = LeaveType::where('name', 'إجازة دراسية')->first();
        $this->assertNotNull($created);
        $this->assertSame(10, $created->annual_balance);
        $this->assertFalse($created->is_paid);
        $this->assertTrue($created->requires_approval);
        $this->assertSame(GeneralStatus::ACTIVE, $created->status);

        $component
            ->assertSet('data.leave_type_id', $created->id)
            ->mountAction(TestAction::make('edit_leave_type')->schemaComponent('leave_type_id'))
            ->setActionData([
                'name' => 'إجازة دراسية محدثة',
                'annual_balance' => 15,
                'status' => 'inactive',
                'is_paid' => true,
                'requires_approval' => false,
            ])
            ->callMountedAction()
            ->assertSet('data.leave_type_id', null);

        $created->refresh();
        $this->assertSame('إجازة دراسية محدثة', $created->name);
        $this->assertSame(15, $created->annual_balance);
        $this->assertTrue($created->is_paid);
        $this->assertFalse($created->requires_approval);
        $this->assertSame(GeneralStatus::INACTIVE, $created->status);
    }

    public function test_quick_creating_an_inactive_type_does_not_select_it(): void
    {
        foreach (['view_any_leave', 'create_leave', 'create_leave_type'] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        $user = User::factory()->create(['user_type' => UserType::SAUDI_EMPLOYEE]);
        $user->givePermissionTo(['view_any_leave', 'create_leave', 'create_leave_type']);
        $this->actingAs($user);

        Livewire::test(CreateLeave::class)
            ->mountAction(TestAction::make('createOption')->schemaComponent('leave_type_id'))
            ->setActionData(['name' => 'Disabled type', 'annual_balance' => 10, 'status' => 'inactive'])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertSet('data.leave_type_id', null);

        $this->assertDatabaseHas('leave_types', ['name' => 'Disabled type', 'status' => 'inactive']);
    }

    public function test_filling_the_leave_form_without_a_type_clears_the_displayed_balance(): void
    {
        $user = User::factory()->create(['user_type' => UserType::SAUDI_EMPLOYEE]);
        $user->givePermissionTo([
            Permission::findOrCreate('view_any_leave', 'web'),
            Permission::findOrCreate('create_leave', 'web'),
        ]);
        $employeeId = DB::table('employees')->insertGetId([
            'user_id' => $user->id,
            'hire_date' => '2020-01-01',
        ]);
        $this->actingAs($user);

        $page = Livewire::test(CreateLeave::class)->instance();
        $page->form->fill([
            'employee_id' => $employeeId,
            'leave_type_id' => null,
            'available_days_display' => 30,
        ]);

        $this->assertNull($page->data['available_days_display']);
    }

    public function test_dedicated_annual_type_cannot_be_renamed_or_disabled_from_either_edit_path(): void
    {
        foreach (['view_any_leave', 'create_leave', 'update_leave_type'] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        $user = User::factory()->create(['user_type' => UserType::SAUDI_EMPLOYEE]);
        $user->givePermissionTo(['view_any_leave', 'create_leave', 'update_leave_type']);
        $this->actingAs($user);

        $leaveType = LeaveType::findOrFail(1);
        Livewire::test(CreateLeave::class)
            ->mountAction(TestAction::make('edit_leave_type')->schemaComponent('leave_type_id'))
            ->setActionData(['name' => 'Renamed via quick action', 'status' => 'inactive', 'annual_balance' => 28])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertSet('data.leave_type_id', $leaveType->id);

        $leaveType->refresh();
        $this->assertSame(AnnualLeaveType::DEDICATED_NAME, $leaveType->name);
        $this->assertSame(GeneralStatus::ACTIVE, $leaveType->status);
        $this->assertSame(28, $leaveType->annual_balance);

        Livewire::test(EditLeaveType::class, ['record' => $leaveType->getRouteKey()])
            ->fillForm(['name' => 'Renamed via resource', 'status' => 'inactive', 'annual_balance' => 29])
            ->call('save')
            ->assertHasNoFormErrors();

        $leaveType->refresh();
        $this->assertSame(AnnualLeaveType::DEDICATED_NAME, $leaveType->name);
        $this->assertSame(GeneralStatus::ACTIVE, $leaveType->status);
        $this->assertSame(29, $leaveType->annual_balance);

        LeaveTypeService::update($leaveType, ['name' => 'Renamed via service', 'status' => 'inactive']);
        $leaveType->refresh();
        $this->assertSame(AnnualLeaveType::DEDICATED_NAME, $leaveType->name);
        $this->assertSame(GeneralStatus::ACTIVE, $leaveType->status);
    }

    public function test_quick_edit_keeps_the_same_name_without_unique_error(): void
    {
        foreach (['create_leave', 'view_any_leave', 'update_leave_type'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }

        $admin = User::factory()->create(['user_type' => UserType::SAUDI_EMPLOYEE]);
        $admin->givePermissionTo(['create_leave', 'view_any_leave', 'update_leave_type']);
        $this->actingAs($admin);

        $leaveType = LeaveType::create(['name' => 'Exam Leave', 'annual_balance' => 5]);

        Livewire::test(CreateLeave::class)
            ->set('data.leave_type_id', $leaveType->id)
            ->mountAction(TestAction::make('edit_leave_type')->schemaComponent('leave_type_id'))
            ->assertActionDataSet([
                'name' => 'Exam Leave',
                'annual_balance' => 5,
                'status' => 'active',
            ])
            ->setActionData(['annual_balance' => 9])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $leaveType->refresh();
        $this->assertSame('Exam Leave', $leaveType->name);
        $this->assertSame(9, $leaveType->annual_balance);
    }

    public function test_service_rejects_writes_without_leave_type_permissions(): void
    {
        $user = User::factory()->create(['user_type' => UserType::SAUDI_EMPLOYEE]);
        $this->actingAs($user);

        try {
            LeaveTypeService::create(['name' => 'Blocked']);
            $this->fail('Expected create to be rejected.');
        } catch (AuthorizationException) {
            $this->assertFalse(LeaveType::where('name', 'Blocked')->exists());
        }

        $this->expectException(AuthorizationException::class);
        LeaveTypeService::update(LeaveType::findOrFail(1), ['name' => 'Renamed']);
    }

    public function test_inactive_leave_types_are_hidden_from_active_options_unless_explicitly_included(): void
    {
        $active = LeaveType::create(['name' => 'Sick Leave', 'status' => 'active']);
        $inactive = LeaveType::create(['name' => 'Archived Leave', 'status' => 'inactive']);

        $defaultOptions = LeaveBalanceService::getLeaveTypeOptions();
        $this->assertArrayHasKey($active->id, $defaultOptions);
        $this->assertArrayNotHasKey($inactive->id, $defaultOptions);

        $withExisting = LeaveBalanceService::getLeaveTypeOptions(includeId: $inactive->id);
        $this->assertArrayHasKey($inactive->id, $withExisting);

        $allOptions = LeaveBalanceService::getLeaveTypeOptions(onlyActive: false);
        $this->assertArrayHasKey($inactive->id, $allOptions);
    }

    public function test_format_return_difference_info_handles_all_return_states(): void
    {
        $endDate = now()->subDays(3)->format('Y-m-d');

        $this->assertStringContainsString('✓', LeaveBalanceService::formatReturnDifferenceInfo($endDate, now()->subDays(4)->format('Y-m-d')));
        $this->assertStringContainsString('✓', LeaveBalanceService::formatReturnDifferenceInfo($endDate, $endDate));
        $this->assertStringContainsString('⚠️', LeaveBalanceService::formatReturnDifferenceInfo($endDate, now()->subDays(1)->format('Y-m-d')));
        $this->assertStringContainsString('⚠️', LeaveBalanceService::formatReturnDifferenceInfo($endDate, null));
        $this->assertSame(
            __('leaves.fields.return_diff_pending'),
            LeaveBalanceService::formatReturnDifferenceInfo(now()->addDays(2)->format('Y-m-d'), null)
        );
    }

    public function test_unauthorized_user_cannot_see_quick_create_or_edit_leave_type_actions(): void
    {
        foreach (['create_leave', 'view_any_leave'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }

        $user = User::factory()->create(['user_type' => UserType::SAUDI_EMPLOYEE]);
        $user->givePermissionTo(['create_leave', 'view_any_leave']);

        $this->actingAs($user);

        Livewire::test(CreateLeave::class)
            ->assertActionHidden(TestAction::make('createOption')->schemaComponent('leave_type_id'))
            ->assertActionHidden(TestAction::make('edit_leave_type')->schemaComponent('leave_type_id'));
    }
}
