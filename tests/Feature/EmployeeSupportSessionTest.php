<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\UserType;
use App\Filament\Resources\ForeignEmployees\ForeignEmployeeResource;
use App\Filament\Resources\SaudiEmployees\Pages\ListSaudiEmployees;
use App\Filament\Resources\SaudiEmployees\SaudiEmployeeResource;
use App\Filament\Resources\TemporaryEmployees\TemporaryEmployeeResource;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class EmployeeSupportSessionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.employee_support_enabled' => true]);
    }

    public function test_disabled_support_hides_the_action_and_blocks_a_previously_rendered_button(): void
    {
        $company = Company::create(['trade_name' => 'Disabled Toggle Fixture Company', 'status' => 'active']);
        $administrator = $this->signIn(UserType::SUPER_ADMIN);
        $employee = $this->employee('Saudi Toggle Fixture', $company);
        $this->employee('Foreign Toggle Fixture', $company, UserType::FOREIGN_EMPLOYEE);
        $this->employee('Temporary Toggle Fixture', $company, employmentType: EmploymentType::TEMPORARY);

        $list = $this->get(SaudiEmployeeResource::getUrl())->assertOk()->assertSee(__('employee_support.start'));

        config(['app.employee_support_enabled' => false]);

        $this->get(SaudiEmployeeResource::getUrl())->assertOk()->assertDontSee(__('employee_support.start'));
        $this->get(ForeignEmployeeResource::getUrl())->assertOk()->assertDontSee(__('employee_support.start'));
        $this->get(TemporaryEmployeeResource::getUrl())->assertOk()->assertDontSee(__('employee_support.start'));

        $this->mountSupportAction($list, $employee)->assertOk()->assertJsonMissingPath('components.0.effects.redirect');
        $this->assertAuthenticatedAs($administrator);
        $this->assertSessionMissingSupport();
    }

    public function test_super_admin_can_switch_from_employee_lists_and_return_with_a_new_session(): void
    {
        $company = Company::create(['trade_name' => 'Support Fixture Company', 'status' => 'active']);
        $administrator = $this->signIn(UserType::SUPER_ADMIN);
        $employee = $this->employee('Support Fixture Employee', $company);
        $employee->user->givePermissionTo(Permission::findOrCreate('view_any_saudi_employee', 'web'));
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Support Fixture Branch']);
        $employee->update(['branch_id' => $branch->id]);

        $otherBranch = Branch::create(['company_id' => $company->id, 'name' => 'Outside Fixture Branch']);
        $this->employee('Other Branch Fixture Employee', $company)->update(['branch_id' => $otherBranch->id]);

        $this->employee('Foreign Fixture', $company, UserType::FOREIGN_EMPLOYEE);
        $this->employee('Temporary Fixture', $company, employmentType: EmploymentType::TEMPORARY);
        $outsideCompany = Company::create(['trade_name' => 'Outside Fixture Company', 'status' => 'active']);
        $this->employee('Outside Fixture Employee', $outsideCompany);

        $this->get(ForeignEmployeeResource::getUrl())->assertOk()->assertSee(__('employee_support.start'));
        $this->get(TemporaryEmployeeResource::getUrl())->assertOk()->assertSee(__('employee_support.start'));

        $oldSession = session()->getId();
        $oldToken = session()->token();
        $this->startFromList($employee);

        $this->assertAuthenticatedAs($employee->user);
        $this->assertNotSame($oldSession, session()->getId());
        $this->assertNotSame($oldToken, session()->token());

        config(['app.employee_support_enabled' => false]);

        auth()->forgetGuards();
        $list = $this->get(SaudiEmployeeResource::getUrl())
            ->assertOk()
            ->assertSee(__('employee_support.active_as', ['name' => $employee->user->name]))
            ->assertSee(__('employee_support.return'))
            ->assertDontSee('Outside Fixture Employee')
            ->assertDontSee('Other Branch Fixture Employee')
            ->assertDontSee(__('employee_support.start'));
        $this->assertStringContainsString('no-store', $list->headers->get('Cache-Control'));

        $this->app->instance('env', 'local');
        $this->post(route('employee-support.return'), ['_token' => $oldToken])->assertStatus(419);
        $this->assertAuthenticatedAs($employee->user);

        $this->post(route('employee-support.return'), ['_token' => session()->token()])
            ->assertStatus(303)
            ->assertRedirect(SaudiEmployeeResource::getUrl());
        $this->assertAuthenticatedAs($administrator);
        $this->assertSessionMissingSupport();
    }

    public function test_employee_list_action_rejects_regular_admins_and_ineligible_targets(): void
    {
        $company = Company::create(['trade_name' => 'Guard Fixture Company', 'status' => 'active']);
        $administrator = $this->signIn(UserType::ADMIN);
        Employee::create(['user_id' => $administrator->id, 'company_id' => $company->id]);
        $administrator->givePermissionTo(Permission::findOrCreate('view_any_saudi_employee', 'web'));
        $employee = $this->employee('Guard Fixture Employee', $company);

        $list = $this->get(SaudiEmployeeResource::getUrl())->assertOk()->assertDontSee(__('employee_support.start'));
        $this->mountSupportAction($list, $employee)->assertOk()->assertJsonMissingPath('components.0.effects.redirect');
        $this->assertAuthenticatedAs($administrator);
        $this->assertSessionMissingSupport();

        $superAdmin = $this->signIn(UserType::SUPER_ADMIN);
        $employee->user->update(['status' => 'inactive']);
        $list = $this->get(SaudiEmployeeResource::getUrl())->assertOk()->assertDontSee(__('employee_support.start'));
        $this->mountSupportAction($list, $employee)->assertOk()->assertJsonMissingPath('components.0.effects.redirect');
        $this->assertAuthenticatedAs($superAdmin);
        $this->assertSessionMissingSupport();
    }

    public function test_expired_livewire_request_returns_to_the_administrator_without_calling_the_action(): void
    {
        $company = Company::create(['trade_name' => 'Timeout Fixture Company', 'status' => 'active']);
        $administrator = $this->signIn(UserType::SUPER_ADMIN);
        $employee = $this->employee('Timeout Fixture Employee', $company);
        $employee->user->givePermissionTo(Permission::findOrCreate('view_any_saudi_employee', 'web'));
        $this->startFromList($employee);

        $this->travel(14)->minutes();
        $list = $this->get(SaudiEmployeeResource::getUrl())->assertOk();
        $this->assertAuthenticatedAs($employee->user);

        $this->travel(1)->minutes();
        $this->mountSupportAction($list, $employee)->assertStatus(303)->assertRedirect(SaudiEmployeeResource::getUrl());
        $this->assertAuthenticatedAs($administrator);
        $this->assertSessionMissingSupport();
    }

    public function test_revoked_administrator_cannot_be_restored(): void
    {
        $company = Company::create(['trade_name' => 'Revocation Fixture Company', 'status' => 'active']);
        $administrator = $this->signIn(UserType::SUPER_ADMIN);
        $employee = $this->employee('Revocation Fixture Employee', $company);
        $this->startFromList($employee);

        $administrator->update(['user_type' => UserType::ADMIN]);

        $this->post(route('employee-support.return'))->assertStatus(303)->assertRedirect(route('filament.admin.auth.login'));
        $this->assertGuest();
        $this->assertSessionMissingSupport();
    }

    public function test_employee_disabled_during_support_is_returned_to_the_administrator(): void
    {
        $company = Company::create(['trade_name' => 'Disabled Fixture Company', 'status' => 'active']);
        $administrator = $this->signIn(UserType::SUPER_ADMIN);
        $employee = $this->employee('Disabled Fixture Employee', $company);
        $this->startFromList($employee);

        $employee->user->update(['status' => 'inactive']);
        auth()->forgetGuards();

        $this->get(route('filament.admin.pages.dashboard'))->assertStatus(303)->assertRedirect(SaudiEmployeeResource::getUrl());
        $this->assertAuthenticatedAs($administrator);
        $this->assertSessionMissingSupport();
    }

    public function test_logout_ends_support_without_changing_the_employees_remember_token(): void
    {
        $company = Company::create(['trade_name' => 'Logout Fixture Company', 'status' => 'active']);
        $this->signIn(UserType::SUPER_ADMIN);
        $employee = $this->employee('Logout Fixture Employee', $company);
        $token = $employee->user->getRememberToken();
        $this->startFromList($employee);

        $this->post(route('filament.admin.auth.logout'))->assertStatus(303)->assertRedirect(route('filament.admin.auth.login'));
        $this->assertGuest();
        $this->assertSessionMissingSupport();
        $this->assertSame($token, $employee->user->fresh()->getRememberToken());
    }

    private function startFromList(Employee $employee): void
    {
        $list = $this->get(SaudiEmployeeResource::getUrl())->assertOk()->assertSee(__('employee_support.start'));
        $response = $this->mountSupportAction($list, $employee)
            ->assertOk()
            ->assertJsonPath('components.0.effects.redirect', route('filament.admin.pages.dashboard'))
            ->assertCookieExpired(auth()->guard()->getRecallerName());

        $cookieName = config('session.cookie');
        $this->withCookie($cookieName, $response->getCookie($cookieName)->getValue());
    }

    private function mountSupportAction(TestResponse $list, Employee $employee): TestResponse
    {
        $livewire = app('livewire');
        $listComponent = $livewire->new(ListSaudiEmployees::class)->getName();
        preg_match_all('/wire:snapshot="([^"]+)"/', $list->getContent(), $matches);

        foreach ($matches[1] as $encodedSnapshot) {
            $snapshot = html_entity_decode($encodedSnapshot, ENT_QUOTES, 'UTF-8');

            if (json_decode($snapshot, true)['memo']['name'] === $listComponent) {
                return $this->withCredentials()->postJson($livewire->getUpdateUri(), [
                    '_token' => session()->token(),
                    'components' => [[
                        'snapshot' => $snapshot,
                        'updates' => [],
                        'calls' => [[
                            'path' => '',
                            'method' => 'mountAction',
                            'params' => ['employeeSupport', [], ['table' => true, 'recordKey' => $employee->id]],
                        ]],
                    ]],
                ], ['X-Livewire' => 'true']);
            }
        }

        $this->fail('The employee list Livewire snapshot was not present.');
    }

    private function signIn(UserType $type): User
    {
        $user = User::factory()->create(['user_type' => $type, 'status' => 'active']);
        $this->actingAs($user);
        $this->withSession([auth()->guard()->getName() => $user->id]);
        $this->withCookie(config('session.cookie'), session()->getId());

        return $user;
    }

    private function employee(
        string $name,
        Company $company,
        UserType $type = UserType::SAUDI_EMPLOYEE,
        EmploymentType $employmentType = EmploymentType::FULL_TIME,
    ): Employee {
        $user = User::factory()->create(['name' => $name, 'user_type' => $type, 'status' => 'active']);

        return Employee::create(['user_id' => $user->id, 'company_id' => $company->id, 'employment_type' => $employmentType]);
    }

    private function assertSessionMissingSupport(): void
    {
        $this->assertFalse(session()->has('employee_support'));
    }
}
