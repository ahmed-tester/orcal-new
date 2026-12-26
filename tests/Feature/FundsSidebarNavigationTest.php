<?php

namespace Tests\Feature;

use App\Enums\UserType;
use App\Filament\Components\SectionSubNavigationActions;
use App\Filament\Pages\LoanFundPolicyPage;
use App\Filament\Pages\LoanFundStatement;
use App\Filament\Pages\RoscaFundPolicyPage;
use App\Filament\Pages\RoscaFundStatement;
use App\Filament\Resources\LoanFundLoanPayments\LoanFundLoanPaymentResource;
use App\Filament\Resources\LoanFundLoans\LoanFundLoanResource;
use App\Filament\Resources\LoanFundMemberPayments\LoanFundMemberPaymentResource;
use App\Filament\Resources\LoanFundMembers\LoanFundMemberResource;
use App\Filament\Resources\LoanFundMembers\Pages\ListLoanFundMembers;
use App\Filament\Resources\LoanFunds\LoanFundResource;
use App\Filament\Resources\LoanFunds\Pages\ListLoanFunds;
use App\Filament\Resources\RoscaFundMembers\RoscaFundMemberResource;
use App\Filament\Resources\RoscaFundPayments\RoscaFundPaymentResource;
use App\Filament\Resources\RoscaFunds\Pages\ListRoscaFunds;
use App\Filament\Resources\RoscaFunds\RoscaFundResource;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class FundsSidebarNavigationTest extends TestCase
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

    private function createEmployeeWithPermissions(array $permissions): User
    {
        $user = User::factory()->create([
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);

        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }

        return $user;
    }

    public function test_funds_group_and_labels_remain_unchanged_in_arabic_and_english(): void
    {
        $classes = [
            LoanFundResource::class => 'navigation.loan_funds',
            LoanFundMemberResource::class => 'navigation.loan_fund_members',
            LoanFundMemberPaymentResource::class => 'funds.loan_fund_member_payments.plural',
            LoanFundLoanResource::class => 'navigation.loan_fund_loans',
            LoanFundLoanPaymentResource::class => 'navigation.loan_fund_loan_payments',
            LoanFundStatement::class => 'navigation.loan_fund_statement',
            LoanFundPolicyPage::class => 'navigation.loan_fund_policy',
            RoscaFundResource::class => 'navigation.rosca_funds',
            RoscaFundMemberResource::class => 'navigation.rosca_fund_members',
            RoscaFundPaymentResource::class => 'navigation.rosca_fund_payments',
            RoscaFundStatement::class => 'navigation.rosca_fund_statement',
            RoscaFundPolicyPage::class => 'navigation.rosca_fund_policy',
        ];

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);

            foreach ($classes as $class => $labelKey) {
                $this->assertSame(__('navigation.funds_group'), $class::getNavigationGroup());
                $this->assertSame(__($labelKey), $class::getNavigationLabel());
            }
        }
    }

    public function test_super_admin_sees_only_primary_funds_entries_in_sidebar(): void
    {
        $this->actingAs($this->createSuperAdmin());

        $this->assertTrue(LoanFundResource::shouldRegisterNavigation());
        $this->assertTrue(RoscaFundResource::shouldRegisterNavigation());

        $this->assertFalse(LoanFundMemberResource::shouldRegisterNavigation());
        $this->assertFalse(LoanFundMemberPaymentResource::shouldRegisterNavigation());
        $this->assertFalse(LoanFundLoanResource::shouldRegisterNavigation());
        $this->assertFalse(LoanFundLoanPaymentResource::shouldRegisterNavigation());
        $this->assertFalse(LoanFundStatement::shouldRegisterNavigation());
        $this->assertFalse(LoanFundPolicyPage::shouldRegisterNavigation());

        $this->assertFalse(RoscaFundMemberResource::shouldRegisterNavigation());
        $this->assertFalse(RoscaFundPaymentResource::shouldRegisterNavigation());
        $this->assertFalse(RoscaFundStatement::shouldRegisterNavigation());
        $this->assertFalse(RoscaFundPolicyPage::shouldRegisterNavigation());
    }

    public function test_unauthenticated_users_do_not_register_funds_sub_navigation(): void
    {
        auth()->logout();

        $this->assertFalse(LoanFundMemberResource::shouldRegisterNavigation());
        $this->assertFalse(LoanFundMemberPaymentResource::shouldRegisterNavigation());
        $this->assertFalse(LoanFundLoanResource::shouldRegisterNavigation());
        $this->assertFalse(LoanFundLoanPaymentResource::shouldRegisterNavigation());
        $this->assertFalse(LoanFundStatement::shouldRegisterNavigation());
        $this->assertFalse(LoanFundPolicyPage::shouldRegisterNavigation());

        $this->assertFalse(RoscaFundMemberResource::shouldRegisterNavigation());
        $this->assertFalse(RoscaFundPaymentResource::shouldRegisterNavigation());
        $this->assertFalse(RoscaFundStatement::shouldRegisterNavigation());
        $this->assertFalse(RoscaFundPolicyPage::shouldRegisterNavigation());
    }

    public function test_restricted_users_get_single_priority_fallback_in_sidebar(): void
    {
        // Only loan fund member view permission (also satisfies LoanFundMemberPaymentPolicy::viewAny)
        $memberOnly = $this->createEmployeeWithPermissions(['view_any_loan_fund_member']);
        $this->actingAs($memberOnly);

        $this->assertFalse(LoanFundResource::canViewAny());
        $this->assertTrue(LoanFundMemberResource::shouldRegisterNavigation());
        $this->assertFalse(LoanFundMemberPaymentResource::shouldRegisterNavigation());
        $this->assertFalse(LoanFundLoanResource::shouldRegisterNavigation());
        $this->assertFalse(LoanFundLoanPaymentResource::shouldRegisterNavigation());
        $this->assertFalse(LoanFundPolicyPage::shouldRegisterNavigation());

        // Only loan repayment permission
        $repaymentOnly = $this->createEmployeeWithPermissions(['view_any_loan_fund_loan_payment']);
        $this->actingAs($repaymentOnly);

        $this->assertFalse(LoanFundMemberResource::shouldRegisterNavigation());
        $this->assertFalse(LoanFundMemberPaymentResource::shouldRegisterNavigation());
        $this->assertFalse(LoanFundLoanResource::shouldRegisterNavigation());
        $this->assertTrue(LoanFundLoanPaymentResource::shouldRegisterNavigation());
        $this->assertFalse(LoanFundPolicyPage::shouldRegisterNavigation());

        // Only Salifni statement permission
        $loanStatementOnly = $this->createEmployeeWithPermissions(['view_loan_fund_statement']);
        $this->actingAs($loanStatementOnly);

        $this->assertFalse(LoanFundResource::canViewAny());
        $this->assertTrue(LoanFundStatement::shouldRegisterNavigation());
        $this->assertFalse(LoanFundPolicyPage::shouldRegisterNavigation());

        // Only Salifni policy permission
        $loanPolicyOnly = $this->createEmployeeWithPermissions(['view_loan_fund_policy']);
        $this->actingAs($loanPolicyOnly);

        $this->assertFalse(LoanFundMemberResource::shouldRegisterNavigation());
        $this->assertFalse(LoanFundMemberPaymentResource::shouldRegisterNavigation());
        $this->assertFalse(LoanFundLoanResource::shouldRegisterNavigation());
        $this->assertFalse(LoanFundLoanPaymentResource::shouldRegisterNavigation());
        $this->assertFalse(LoanFundStatement::shouldRegisterNavigation());
        $this->assertTrue(LoanFundPolicyPage::shouldRegisterNavigation());

        // Only ROSCA statement permission
        $roscaStatementOnly = $this->createEmployeeWithPermissions(['view_rosca_fund_statement']);
        $this->actingAs($roscaStatementOnly);

        $this->assertFalse(RoscaFundResource::canViewAny());
        $this->assertTrue(RoscaFundStatement::shouldRegisterNavigation());
        $this->assertFalse(RoscaFundPolicyPage::shouldRegisterNavigation());

        // ROSCA member + payment permissions without ROSCA funds permission -> only member registers
        $roscaMemberAndPayment = $this->createEmployeeWithPermissions([
            'view_any_rosca_fund_member',
            'view_any_rosca_fund_payment',
        ]);
        $this->actingAs($roscaMemberAndPayment);

        $this->assertFalse(RoscaFundResource::canViewAny());
        $this->assertTrue(RoscaFundMemberResource::shouldRegisterNavigation());
        $this->assertFalse(RoscaFundPaymentResource::shouldRegisterNavigation());
        $this->assertFalse(RoscaFundPolicyPage::shouldRegisterNavigation());

        // Only ROSCA policy permission
        $roscaPolicyOnly = $this->createEmployeeWithPermissions(['view_rosca_fund_policy']);
        $this->actingAs($roscaPolicyOnly);

        $this->assertFalse(RoscaFundMemberResource::shouldRegisterNavigation());
        $this->assertFalse(RoscaFundPaymentResource::shouldRegisterNavigation());
        $this->assertTrue(RoscaFundPolicyPage::shouldRegisterNavigation());
    }

    public function test_sub_navigation_actions_match_exact_labels_and_urls(): void
    {
        $this->actingAs($this->createSuperAdmin());
        app()->setLocale('ar');

        $loanActions = collect(SectionSubNavigationActions::loanFunds('funds'))->keyBy(fn ($action) => $action->getName());

        $this->assertSame([
            'navLoanFunds',
            'navLoanFundMembers',
            'navLoanFundMemberPayments',
            'navLoanFundLoans',
            'navLoanFundLoanPayments',
            'navLoanFundStatement',
            'navLoanFundPolicy',
        ], $loanActions->keys()->all());

        $this->assertSame(LoanFundResource::getNavigationLabel(), $loanActions['navLoanFunds']->getLabel());
        $this->assertSame(LoanFundResource::getUrl('index'), $loanActions['navLoanFunds']->getUrl());
        $this->assertSame(LoanFundMemberResource::getNavigationLabel(), $loanActions['navLoanFundMembers']->getLabel());
        $this->assertSame(LoanFundMemberResource::getUrl('index'), $loanActions['navLoanFundMembers']->getUrl());
        $this->assertSame(LoanFundMemberPaymentResource::getNavigationLabel(), $loanActions['navLoanFundMemberPayments']->getLabel());
        $this->assertSame(LoanFundMemberPaymentResource::getUrl('index'), $loanActions['navLoanFundMemberPayments']->getUrl());
        $this->assertSame(LoanFundLoanResource::getNavigationLabel(), $loanActions['navLoanFundLoans']->getLabel());
        $this->assertSame(LoanFundLoanResource::getUrl('index'), $loanActions['navLoanFundLoans']->getUrl());
        $this->assertSame(LoanFundLoanPaymentResource::getNavigationLabel(), $loanActions['navLoanFundLoanPayments']->getLabel());
        $this->assertSame(LoanFundLoanPaymentResource::getUrl('index'), $loanActions['navLoanFundLoanPayments']->getUrl());
        $this->assertSame(LoanFundPolicyPage::getNavigationLabel(), $loanActions['navLoanFundPolicy']->getLabel());
        $this->assertSame(LoanFundPolicyPage::getUrl(), $loanActions['navLoanFundPolicy']->getUrl());

        $roscaActions = collect(SectionSubNavigationActions::roscaFunds('funds'))->keyBy(fn ($action) => $action->getName());

        $this->assertSame([
            'navRoscaFunds',
            'navRoscaFundMembers',
            'navRoscaFundPayments',
            'navRoscaFundStatement',
            'navRoscaFundPolicy',
        ], $roscaActions->keys()->all());

        $this->assertSame(RoscaFundResource::getNavigationLabel(), $roscaActions['navRoscaFunds']->getLabel());
        $this->assertSame(RoscaFundResource::getUrl('index'), $roscaActions['navRoscaFunds']->getUrl());
        $this->assertSame(RoscaFundMemberResource::getNavigationLabel(), $roscaActions['navRoscaFundMembers']->getLabel());
        $this->assertSame(RoscaFundMemberResource::getUrl('index'), $roscaActions['navRoscaFundMembers']->getUrl());
        $this->assertSame(RoscaFundPaymentResource::getNavigationLabel(), $roscaActions['navRoscaFundPayments']->getLabel());
        $this->assertSame(RoscaFundPaymentResource::getUrl('index'), $roscaActions['navRoscaFundPayments']->getUrl());
        $this->assertSame(RoscaFundPolicyPage::getNavigationLabel(), $roscaActions['navRoscaFundPolicy']->getLabel());
        $this->assertSame(RoscaFundPolicyPage::getUrl(), $roscaActions['navRoscaFundPolicy']->getUrl());
    }

    public function test_funds_pages_render_header_navigation_and_respect_permissions(): void
    {
        $this->actingAs($this->createSuperAdmin());

        Livewire::test(ListLoanFunds::class)
            ->assertSuccessful()
            ->assertActionVisible('navLoanFunds')
            ->assertActionVisible('navLoanFundMembers')
            ->assertActionVisible('navLoanFundMemberPayments')
            ->assertActionVisible('navLoanFundLoans')
            ->assertActionVisible('navLoanFundLoanPayments')
            ->assertActionVisible('navLoanFundPolicy')
            ->assertActionHasUrl('navLoanFundMembers', LoanFundMemberResource::getUrl('index'))
            ->assertActionHasUrl('navLoanFundPolicy', LoanFundPolicyPage::getUrl());

        Livewire::test(ListLoanFundMembers::class)
            ->assertSuccessful()
            ->assertActionVisible('navLoanFunds')
            ->assertActionVisible('navLoanFundMembers');

        Livewire::test(LoanFundPolicyPage::class)
            ->assertSuccessful()
            ->assertActionVisible('navLoanFunds')
            ->assertActionVisible('navLoanFundPolicy');

        Livewire::test(ListRoscaFunds::class)
            ->assertSuccessful()
            ->assertActionVisible('navRoscaFunds')
            ->assertActionVisible('navRoscaFundMembers')
            ->assertActionVisible('navRoscaFundPayments')
            ->assertActionVisible('navRoscaFundPolicy')
            ->assertActionHasUrl('navRoscaFundPayments', RoscaFundPaymentResource::getUrl('index'))
            ->assertActionHasUrl('navRoscaFundPolicy', RoscaFundPolicyPage::getUrl());

        Livewire::test(RoscaFundPolicyPage::class)
            ->assertSuccessful()
            ->assertActionVisible('navRoscaFunds')
            ->assertActionVisible('navRoscaFundPolicy');

        $restricted = $this->createEmployeeWithPermissions(['view_any_loan_fund_member']);
        $this->actingAs($restricted);

        Livewire::test(ListLoanFundMembers::class)
            ->assertSuccessful()
            ->assertActionHidden('navLoanFunds')
            ->assertActionVisible('navLoanFundMembers')
            ->assertActionVisible('navLoanFundMemberPayments')
            ->assertActionHidden('navLoanFundLoans')
            ->assertActionHidden('navLoanFundLoanPayments')
            ->assertActionHidden('navLoanFundPolicy');
    }
}
