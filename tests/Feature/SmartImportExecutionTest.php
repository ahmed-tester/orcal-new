<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\LoanFund;
use App\Models\LoanFundLoan;
use App\Models\LoanFundMember;
use App\Models\Payroll\PayrollRecord;
use App\Models\RoscaFund;
use App\Models\RoscaFundMember;
use App\Models\Ticket;
use App\Models\User;
use App\Services\AI\EmployeeNameMatcher;
use App\Services\AI\GeminiProcessorService;
use App\Services\AI\GeminiToolRegistry;
use App\Services\AI\Security\SmartImportAuthorizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class SmartImportExecutionTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private GeminiToolRegistry $registry;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Queue::fake();
        EmployeeNameMatcher::reset();
        $this->registry = new GeminiToolRegistry;
        $this->company = Company::create(['trade_name' => 'Visible Company', 'status' => 'active']);
        $this->admin = User::factory()->create(['user_type' => 'super_admin', 'status' => 'active']);
    }

    private function staff(string $name, ?Branch $branch = null): User
    {
        $user = User::factory()->create(['name' => $name, 'user_type' => 'saudi_employee', 'status' => 'active']);
        Employee::create([
            'user_id' => $user->id, 'company_id' => $this->company->id, 'branch_id' => $branch?->id,
            'daily_work_hours' => 8, 'basic_salary' => 4000, 'status' => 'active',
        ]);

        return $user;
    }

    public function test_explicit_actor_owns_ticket_and_original_guard_is_restored(): void
    {
        $actor = $this->staff('Ticket Author');
        $data = ['subject' => 'Test', 'description' => 'Example', 'company_id' => $this->company->id];
        $this->assertGuest();
        $this->assertTrue($this->registry->executeTool('create_ticket_record', $data, $actor)['success']);
        $this->assertGuest();
        $this->actingAs($this->admin);
        $this->assertTrue($this->registry->executeTool('create_ticket_record', $data, $actor)['success']);
        $this->assertAuthenticatedAs($this->admin);
        $this->assertSame([$actor->id, $actor->id], Ticket::pluck('user_id')->all());
        $actor->newQuery()->whereKey($actor->id)->update(['status' => 'inactive']);
        $this->assertFalse($this->registry->executeTool('create_ticket_record', $data, $actor)['success']);
        $this->assertSame(2, Ticket::count());
    }

    public function test_payroll_checks_actual_operation_and_branch_and_leaves_denied_records_intact(): void
    {
        $branch = Branch::create(['name' => 'East', 'company_id' => $this->company->id, 'status' => 'active']);
        $other = Branch::create(['name' => 'West', 'company_id' => $this->company->id, 'status' => 'active']);
        $actor = $this->staff('Payroll Operator', $branch);
        $recipient = $this->staff('Recipient East', $branch);
        $outside = $this->staff('Recipient West', $other);
        $actor->givePermissionTo(Permission::findOrCreate('create_payroll_record', 'web'));
        $data = ['company_id' => $this->company->id, 'basic_salary' => 4000, 'payroll_month' => '2026-10'];
        $run = fn (array $args) => $this->registry->executeTool('create_payroll_record', $args, $actor);
        $this->assertFalse($run($data + ['employee_identifier' => $outside->name])['success']);
        $this->assertDatabaseCount('payroll_records', 0);
        $data['employee_identifier'] = $recipient->name;
        $created = $run($data);
        $this->assertTrue($created['success'], $created['message']);
        $record = PayrollRecord::sole();
        $this->assertSame($recipient->employee->id, $record->employee_id);
        $before = $record->getRawOriginal();
        $data['basic_salary'] = 5100;
        $this->assertSame('forbidden_payroll_write', $run($data)['error_code']);
        $this->assertSame($before, $record->fresh()->getRawOriginal());
        $actor->givePermissionTo(Permission::findOrCreate('update_payroll_record', 'web'));
        $updated = $run($data);
        $this->assertTrue($updated['success'], $updated['message']);
        $this->assertSame(5100.0, (float) $record->fresh()->basic_salary);
        $this->assertDatabaseCount('payroll_records', 1);
    }

    public function test_shared_fund_names_and_members_are_unique_across_company_selections(): void
    {
        $other = Company::create(['trade_name' => 'Other Company', 'status' => 'active']);
        foreach (['loan', 'rosca'] as $type) {
            $tool = 'create_'.$type.'_fund';
            $fund = ['fund_name' => 'One Fund', 'monthly_installment' => 100, 'members_count' => 6, 'start_date' => '2026-10-01'];
            $member = ['fund_name' => 'One Fund', 'rosca_name' => 'One Fund', 'monthly_installment' => 100, 'full_name' => 'Test Member'];
            foreach ([$this->company, $other] as $company) {
                $context = ['company_id' => $company->id];
                $expected = $company->is($this->company);
                $result = $this->registry->executeTool($tool, $fund + $context, $this->admin);
                $this->assertSame($expected, $result['success'], $result['message']);
                $result = $this->registry->executeTool($tool.'_member', $member + $context, $this->admin);
                $this->assertSame($expected, $result['success'], $result['message']);
            }
        }

        $this->assertSame(LoanFund::sole()->id, LoanFundMember::sole()->loan_fund_id);
        $this->assertSame(RoscaFund::sole()->id, RoscaFundMember::sole()->rosca_fund_id);
        $this->assertSame('One Fund', RoscaFund::sole()->fund_name);

        $payment = ['member_identifier' => 'Test Member', 'amount' => 100, 'period_month' => '2026-10'];
        $this->assertTrue($this->registry->executeTool('create_rosca_payment', $payment, $this->admin)['success']);
        $this->assertFalse($this->registry->executeTool('create_rosca_payment', $payment, $this->admin)['success']);
        $this->assertDatabaseCount('rosca_fund_payments', 1);
        $this->assertTrue($this->registry->executeTool('create_loan_fund_loan', ['loan_amount' => 500] + $payment, $this->admin)['success']);
        $this->assertTrue($this->registry->executeTool('create_loan_fund_payment', $payment, $this->admin)['success']);
        $this->assertSame(400.0, (float) LoanFundLoan::sole()->remaining_amount);
    }

    public function test_member_permission_does_not_implicitly_grant_fund_creation(): void
    {
        $user = $this->staff('Member Operator');
        foreach (['loan', 'rosca'] as $type) {
            $name = 'create_'.$type.'_fund_member';
            $user->givePermissionTo(Permission::findOrCreate($name, 'web'));
            $result = $this->registry->executeTool($name, ['full_name' => 'Guest', 'monthly_installment' => 100], $user);
            $this->assertFalse($result['success']);
        }
        $this->assertDatabaseCount('loan_funds', 0);
        $this->assertDatabaseCount('rosca_funds', 0);
    }

    public function test_prompt_filters_company_names_and_destination_labels_exist_for_every_declaration(): void
    {
        $actor = $this->staff('Test Operator');
        Company::create(['trade_name' => 'Private Company', 'status' => 'active']);
        $processor = new class extends GeminiProcessorService
        {
            public function prompt(User $actor): string
            {
                return $this->buildInstructionPrompt($actor);
            }
        };
        $prompt = $processor->prompt($actor);
        $this->assertStringContainsString('Visible Company', $prompt);
        $this->assertStringNotContainsString('Private Company', $prompt);
        $this->assertStringContainsString('Private Company', $processor->prompt($this->admin));
        $names = array_column($this->registry->getDeclarationsForGemini(null, $this->admin)[0]['function_declarations'], 'name');
        foreach (['ar', 'en'] as $locale) {
            $targets = (require lang_path($locale.'/smart_import.php'))['targets'];
            $this->assertSame([], array_diff($names, array_keys($targets)));
            $this->assertArrayNotHasKey('disburse_payroll_salary', $targets);
        }
    }

    public function test_gemini_responses_respect_selected_tools_and_preserve_quota_signal_without_raw_errors(): void
    {
        $processor = new class extends GeminiProcessorService
        {
            public function request(): array
            {
                $previous = self::$exhaustedModels;
                try {
                    return $this->callGemini('fake-key', [['text' => 'test']], [
                        ['function_declarations' => [['name' => 'create_ticket_record']]],
                    ]);
                } finally {
                    self::$exhaustedModels = $previous;
                }
            }
        };
        $candidate = fn (string $name) => ['candidates' => [['content' => ['parts' => [
            ['functionCall' => ['name' => $name, 'args' => []]],
        ]]]]];
        Http::fakeSequence()
            ->push($candidate('create_ticket_record'))
            ->push($candidate('create_user_record'))
            ->whenEmpty(Http::response(['error' => ['message' => 'Quota exceeded for private project']], 429));

        $this->assertTrue($processor->request()['success']);
        $unexpected = $processor->request();
        $this->assertFalse($unexpected['success']);
        $this->assertSame([], $unexpected['candidates']);
        $this->assertSame(__('smart_import.security.target_not_allowed'), $unexpected['message']);
        $quota = $processor->request();
        $this->assertFalse($quota['success']);
        $this->assertTrue($quota['quota_exceeded']);
        $this->assertSame(__('smart_import.service.connection_failed'), $quota['message']);
    }

    public function test_options_share_a_read_snapshot_but_permission_revocation_is_live(): void
    {
        $user = $this->staff('Test Operator');
        $permission = Permission::findOrCreate('create_faq', 'web');
        $user->givePermissionTo($permission);
        $auth = new SmartImportAuthorizationService;
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->assertContains('create_faq_record', $auth->allowedToolNamesForUser($user));
            $this->assertLessThan(45, count(DB::getQueryLog()));
        } finally {
            DB::disableQueryLog();
        }
        $user->revokePermissionTo($permission);
        $this->assertNotContains('create_faq_record', $auth->allowedToolNamesForUser($user));
        $this->assertFalse($this->registry->executeTool('create_faq_record', ['question' => 'Q', 'answer' => 'A'], $user)['success']);
    }

    public function test_tool_errors_do_not_expose_the_exception_or_raw_input(): void
    {
        $result = $this->registry->executeTool('create_payroll_record', [
            'company_id' => $this->company->id, 'basic_salary' => 3000, 'employee_identifier' => 'Example',
            'payroll_month' => 'private-invalid-month',
        ], $this->admin);
        $this->assertFalse($result['success']);
        $this->assertSame(__('smart_import.security.save_failed'), $result['message']);
        $this->assertStringNotContainsString('private-invalid-month', $result['message']);
        $this->assertDatabaseCount('payroll_records', 0);
    }
}
