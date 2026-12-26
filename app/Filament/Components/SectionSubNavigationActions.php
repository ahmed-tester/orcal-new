<?php

namespace App\Filament\Components;

use App\Filament\Pages\AssetFundStatement;
use App\Filament\Pages\DocumentRenewals;
use App\Filament\Pages\LoanFundPolicyPage;
use App\Filament\Pages\LoanFundStatement;
use App\Filament\Pages\ManageSettings;
use App\Filament\Pages\RoscaFundPolicyPage;
use App\Filament\Pages\RoscaFundStatement;
use App\Filament\Pages\SystemDocumentationPage;
use App\Filament\Resources\AssetFunds\AssetFundResource;
use App\Filament\Resources\AssetFundVouchers\AssetFundVoucherResource;
use App\Filament\Resources\Attendance\AttendanceResource;
use App\Filament\Resources\AttendanceDevices\AttendanceDeviceResource;
use App\Filament\Resources\DebtCollections\DebtCollectionResource;
use App\Filament\Resources\Debts\DebtResource;
use App\Filament\Resources\EmployeeRewards\EmployeeRewardResource;
use App\Filament\Resources\InstallmentPayments\InstallmentPaymentResource;
use App\Filament\Resources\Installments\InstallmentResource;
use App\Filament\Resources\InstallmentTypes\InstallmentTypeResource;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\InvoiceTypes\InvoiceTypeResource;
use App\Filament\Resources\LoanFundLoanPayments\LoanFundLoanPaymentResource;
use App\Filament\Resources\LoanFundLoans\LoanFundLoanResource;
use App\Filament\Resources\LoanFundMemberPayments\LoanFundMemberPaymentResource;
use App\Filament\Resources\LoanFundMembers\LoanFundMemberResource;
use App\Filament\Resources\LoanFunds\LoanFundResource;
use App\Filament\Resources\Mail\MailAccounts\MailAccountResource;
use App\Filament\Resources\Mail\MailCategories\MailCategoryResource;
use App\Filament\Resources\Mail\MailExclusionKeywords\MailExclusionKeywordResource;
use App\Filament\Resources\Mail\MailImportanceKeywords\MailImportanceKeywordResource;
use App\Filament\Resources\Mail\MailMessages\MailMessageResource;
use App\Filament\Resources\Mail\MailTrustedDomains\MailTrustedDomainResource;
use App\Filament\Resources\Mail\MailTrustedEmails\MailTrustedEmailResource;
use App\Filament\Resources\PayrollRecords\PayrollRecordResource;
use App\Filament\Resources\RoscaFundMembers\RoscaFundMemberResource;
use App\Filament\Resources\RoscaFundPayments\RoscaFundPaymentResource;
use App\Filament\Resources\RoscaFunds\RoscaFundResource;
use App\Filament\Resources\Services\ServiceResource;
use App\Filament\Resources\ServiceTransactions\ServiceTransactionResource;
use App\Filament\Resources\SupervisionShifts\SupervisionShiftResource;
use App\Filament\Resources\TaskAssignments\TaskAssignmentResource;
use App\Filament\Resources\Tasks\TaskResource;
use App\Filament\Resources\Tickets\TicketResource;
use App\Services\Panel\SectionNavigationService;
use Closure;
use Filament\Actions\Action;

class SectionSubNavigationActions
{
    /**
     * Build top navigation actions for the mail subsystem.
     *
     * @return array<Action>
     */
    public static function mail(string $active): array
    {
        return [
            static::makeNavAction(
                'navMailAccounts',
                __('mail_inbox.nav.accounts'),
                'heroicon-o-at-symbol',
                fn (): string => MailAccountResource::getUrl('index'),
                $active === 'accounts',
                fn (): bool => SectionNavigationService::canAccessClass(MailAccountResource::class),
            ),
            static::makeNavAction(
                'navMailMessages',
                __('mail_inbox.nav.messages'),
                'heroicon-o-inbox',
                fn (): string => MailMessageResource::getUrl('index'),
                $active === 'messages',
                fn (): bool => SectionNavigationService::canAccessClass(MailMessageResource::class),
            ),
            static::makeNavAction(
                'navMailTrustedEmails',
                __('mail_inbox.nav.trusted_emails'),
                'heroicon-o-check-badge',
                fn (): string => MailTrustedEmailResource::getUrl('index'),
                $active === 'trusted_emails',
                fn (): bool => SectionNavigationService::canAccessClass(MailTrustedEmailResource::class),
            ),
            static::makeNavAction(
                'navMailTrustedDomains',
                __('mail_inbox.nav.trusted_domains'),
                'heroicon-o-globe-alt',
                fn (): string => MailTrustedDomainResource::getUrl('index'),
                $active === 'trusted_domains',
                fn (): bool => SectionNavigationService::canAccessClass(MailTrustedDomainResource::class),
            ),
            static::makeNavAction(
                'manageMailCategories',
                __('mail_inbox.nav.categories'),
                'heroicon-o-tag',
                fn (): string => MailCategoryResource::getUrl('index'),
                $active === 'categories',
                fn (): bool => SectionNavigationService::canAccessClass(MailCategoryResource::class),
            ),
            static::makeNavAction(
                'navMailImportanceKeywords',
                __('mail_inbox.nav.importance_keywords'),
                'heroicon-o-sparkles',
                fn (): string => MailImportanceKeywordResource::getUrl('index'),
                $active === 'importance_keywords',
                fn (): bool => SectionNavigationService::canAccessClass(MailImportanceKeywordResource::class),
            ),
            static::makeNavAction(
                'navMailExclusionKeywords',
                __('mail_inbox.nav.exclusion_keywords'),
                'heroicon-o-no-symbol',
                fn (): string => MailExclusionKeywordResource::getUrl('index'),
                $active === 'exclusion_keywords',
                fn (): bool => SectionNavigationService::canAccessClass(MailExclusionKeywordResource::class),
            ),
            static::makeNavAction(
                'navMailSettings',
                __('navigation.mail_settings'),
                'heroicon-o-cog-6-tooth',
                fn (): string => ManageSettings::getUrl(['tab' => 'mail']),
                $active === 'settings',
                fn (): bool => ManageSettings::canAccessMailTab(),
            ),
        ];
    }

    /**
     * Build top navigation actions for support & documentation.
     *
     * @return array<Action>
     */
    public static function support(string $active): array
    {
        return [
            static::makeNavAction(
                'navTickets',
                __('tickets.navigation_label'),
                'heroicon-o-lifebuoy',
                fn (): string => TicketResource::getUrl('index'),
                $active === 'tickets',
                fn (): bool => SectionNavigationService::canAccessClass(TicketResource::class),
            ),
            static::makeNavAction(
                'navSystemDocs',
                __('navigation.system_documentation'),
                'heroicon-o-book-open',
                fn (): string => SystemDocumentationPage::getUrl(),
                $active === 'docs',
                fn (): bool => SectionNavigationService::canAccessClass(SystemDocumentationPage::class),
            )->openUrlInNewTab(),
        ];
    }

    /**
     * Build top navigation actions for manual attendance and biometric devices.
     *
     * @return array<Action>
     */
    public static function attendance(string $active): array
    {
        return [
            static::makeNavAction(
                'navAttendanceManual',
                __('navigation.attendance_manual'),
                'heroicon-o-clock',
                fn (): string => AttendanceResource::getUrl('index'),
                $active === 'manual',
                fn (): bool => SectionNavigationService::canAccessClass(AttendanceResource::class),
            ),
            static::makeNavAction(
                'navAttendanceDevices',
                __('navigation.biometric_devices'),
                'heroicon-o-finger-print',
                fn (): string => AttendanceDeviceResource::getUrl('index'),
                $active === 'devices',
                fn (): bool => SectionNavigationService::canAccessClass(AttendanceDeviceResource::class),
            ),
        ];
    }

    /**
     * Build top navigation actions for invoices and invoice types.
     *
     * @return array<Action>
     */
    public static function invoices(string $active): array
    {
        return [
            static::makeNavAction(
                'navInvoices',
                __('navigation.invoices'),
                'heroicon-o-document-text',
                fn (): string => InvoiceResource::getUrl('index'),
                $active === 'invoices',
                fn (): bool => SectionNavigationService::canAccessClass(InvoiceResource::class),
            ),
            static::makeNavAction(
                'navInvoiceTypes',
                __('navigation.invoice_types'),
                'heroicon-o-folder',
                fn (): string => InvoiceTypeResource::getUrl('index'),
                $active === 'types',
                fn (): bool => SectionNavigationService::canAccessClass(InvoiceTypeResource::class),
            ),
        ];
    }

    /**
     * Build top navigation actions for payroll sheets and employee rewards.
     *
     * @return array<Action>
     */
    public static function payroll(string $active): array
    {
        return [
            static::makeNavAction(
                'navPayroll',
                __('navigation.payroll_records'),
                'heroicon-o-currency-dollar',
                fn (): string => PayrollRecordResource::getUrl('index'),
                $active === 'payroll',
                fn (): bool => SectionNavigationService::canAccessClass(PayrollRecordResource::class),
            ),
            static::makeNavAction(
                'navEmployeeRewards',
                __('navigation.employee_rewards'),
                'heroicon-o-gift',
                fn (): string => EmployeeRewardResource::getUrl('index'),
                $active === 'rewards',
                fn (): bool => SectionNavigationService::canAccessClass(EmployeeRewardResource::class),
            ),
        ];
    }

    /**
     * Build top navigation actions for installments, types, and payments.
     *
     * @return array<Action>
     */
    public static function installments(string $active): array
    {
        return [
            static::makeNavAction(
                'navInstallments',
                __('navigation.installments'),
                'heroicon-o-calendar-days',
                fn (): string => InstallmentResource::getUrl('index'),
                $active === 'installments',
                fn (): bool => SectionNavigationService::canAccessClass(InstallmentResource::class),
            ),
            static::makeNavAction(
                'navInstallmentTypes',
                __('navigation.installment_types'),
                'heroicon-o-tag',
                fn (): string => InstallmentTypeResource::getUrl('index'),
                $active === 'types',
                fn (): bool => SectionNavigationService::canAccessClass(InstallmentTypeResource::class),
            ),
            static::makeNavAction(
                'navInstallmentPayments',
                __('navigation.installment_payments'),
                'heroicon-o-receipt-percent',
                fn (): string => InstallmentPaymentResource::getUrl('index'),
                $active === 'payments',
                fn (): bool => SectionNavigationService::canAccessClass(InstallmentPaymentResource::class),
            ),
        ];
    }

    /**
     * Build top navigation actions for debts and debt collections.
     *
     * @return array<Action>
     */
    public static function debts(string $active): array
    {
        return [
            static::makeNavAction(
                'navDebts',
                __('navigation.debts'),
                'heroicon-o-scale',
                fn (): string => DebtResource::getUrl('index'),
                $active === 'debts',
                fn (): bool => SectionNavigationService::canAccessClass(DebtResource::class),
            ),
            static::makeNavAction(
                'navDebtCollections',
                __('navigation.debt_collections'),
                'heroicon-o-banknotes',
                fn (): string => DebtCollectionResource::getUrl('index'),
                $active === 'collections',
                fn (): bool => SectionNavigationService::canAccessClass(DebtCollectionResource::class),
            ),
        ];
    }

    /**
     * Build top navigation actions for service tracking and service prices.
     *
     * @return array<Action>
     */
    public static function services(string $active): array
    {
        return [
            static::makeNavAction(
                'navServiceTransactions',
                __('navigation.services_tracking'),
                'heroicon-o-clipboard-document-list',
                fn (): string => ServiceTransactionResource::getUrl('index'),
                $active === 'tracking',
                fn (): bool => SectionNavigationService::canAccessClass(ServiceTransactionResource::class),
            ),
            static::makeNavAction(
                'navServices',
                __('navigation.services'),
                'heroicon-o-tag',
                fn (): string => ServiceResource::getUrl('index'),
                $active === 'services',
                fn (): bool => SectionNavigationService::canAccessClass(ServiceResource::class),
            ),
        ];
    }

    /**
     * Build top navigation actions for asset funds, vouchers, and statements.
     *
     * @return array<Action>
     */
    public static function assetFunds(string $active): array
    {
        return [
            static::makeNavAction(
                'navAssetFunds',
                __('navigation.asset_funds'),
                'heroicon-o-building-library',
                fn (): string => AssetFundResource::getUrl('index'),
                $active === 'funds',
                fn (): bool => SectionNavigationService::canAccessClass(AssetFundResource::class),
            ),
            static::makeNavAction(
                'navAssetFundVouchers',
                __('navigation.asset_fund_vouchers'),
                'heroicon-o-document-currency-dollar',
                fn (): string => AssetFundVoucherResource::getUrl('index'),
                $active === 'vouchers',
                fn (): bool => SectionNavigationService::canAccessClass(AssetFundVoucherResource::class),
            ),
            static::makeNavAction(
                'navAssetFundStatement',
                __('navigation.asset_fund_statement'),
                'heroicon-o-chart-bar-square',
                fn (): string => AssetFundStatement::getUrl(),
                $active === 'statement',
                fn (): bool => SectionNavigationService::canAccessClass(AssetFundStatement::class),
            ),
        ];
    }

    /**
     * Build top navigation actions for tasks catalog, assignments, renewals, and supervision.
     *
     * @return array<Action>
     */
    public static function tasks(string $active): array
    {
        return [
            static::makeNavAction(
                'navTasks',
                __('navigation.tasks'),
                'heroicon-o-rectangle-stack',
                fn (): string => TaskResource::getUrl('index'),
                $active === 'tasks',
                fn (): bool => SectionNavigationService::canAccessClass(TaskResource::class),
            ),
            static::makeNavAction(
                'navTaskAssignments',
                __('navigation.task_assignments'),
                'heroicon-o-clipboard-document-check',
                fn (): string => TaskAssignmentResource::getUrl('index'),
                $active === 'assignments',
                fn (): bool => SectionNavigationService::canAccessClass(TaskAssignmentResource::class),
            ),
            static::makeNavAction(
                'navDocumentRenewals',
                __('document_renewals.navigation_label'),
                'heroicon-o-document-check',
                fn (): string => DocumentRenewals::getUrl(),
                $active === 'renewals',
                fn (): bool => SectionNavigationService::canAccessClass(DocumentRenewals::class),
            ),
            static::makeNavAction(
                'navSupervisionShifts',
                __('navigation.supervision_shifts'),
                'heroicon-o-user-group',
                fn (): string => SupervisionShiftResource::getUrl('index'),
                $active === 'supervision',
                fn (): bool => SectionNavigationService::canAccessClass(SupervisionShiftResource::class),
            ),
        ];
    }

    /**
     * Build top navigation actions for Salifni loan funds, members, subscriptions, loans, repayments, and policy.
     *
     * @return array<Action>
     */
    public static function loanFunds(string $active): array
    {
        return [
            static::makeNavAction(
                'navLoanFunds',
                __('navigation.loan_funds'),
                'heroicon-o-banknotes',
                fn (): string => LoanFundResource::getUrl('index'),
                $active === 'funds',
                fn (): bool => SectionNavigationService::canAccessClass(LoanFundResource::class),
            ),
            static::makeNavAction(
                'navLoanFundMembers',
                __('navigation.loan_fund_members'),
                'heroicon-o-user-group',
                fn (): string => LoanFundMemberResource::getUrl('index'),
                $active === 'members',
                fn (): bool => SectionNavigationService::canAccessClass(LoanFundMemberResource::class),
            ),
            static::makeNavAction(
                'navLoanFundMemberPayments',
                __('funds.loan_fund_member_payments.plural'),
                'heroicon-o-calendar',
                fn (): string => LoanFundMemberPaymentResource::getUrl('index'),
                $active === 'member_payments',
                fn (): bool => SectionNavigationService::canAccessClass(LoanFundMemberPaymentResource::class),
            ),
            static::makeNavAction(
                'navLoanFundLoans',
                __('navigation.loan_fund_loans'),
                'heroicon-o-credit-card',
                fn (): string => LoanFundLoanResource::getUrl('index'),
                $active === 'loans',
                fn (): bool => SectionNavigationService::canAccessClass(LoanFundLoanResource::class),
            ),
            static::makeNavAction(
                'navLoanFundLoanPayments',
                __('navigation.loan_fund_loan_payments'),
                'heroicon-o-receipt-percent',
                fn (): string => LoanFundLoanPaymentResource::getUrl('index'),
                $active === 'loan_payments',
                fn (): bool => SectionNavigationService::canAccessClass(LoanFundLoanPaymentResource::class),
            ),
            static::makeNavAction(
                'navLoanFundStatement',
                __('navigation.loan_fund_statement'),
                'heroicon-o-chart-bar-square',
                fn (): string => LoanFundStatement::getUrl(),
                $active === 'statement',
                fn (): bool => SectionNavigationService::canAccessClass(LoanFundStatement::class),
            ),
            static::makeNavAction(
                'navLoanFundPolicy',
                __('navigation.loan_fund_policy'),
                'heroicon-o-document-text',
                fn (): string => LoanFundPolicyPage::getUrl(),
                $active === 'policy',
                fn (): bool => SectionNavigationService::canAccessClass(LoanFundPolicyPage::class),
            ),
        ];
    }

    /**
     * Build top navigation actions for ROSCA funds, members, payment sheets, and policy.
     *
     * @return array<Action>
     */
    public static function roscaFunds(string $active): array
    {
        return [
            static::makeNavAction(
                'navRoscaFunds',
                __('navigation.rosca_funds'),
                'heroicon-o-users',
                fn (): string => RoscaFundResource::getUrl('index'),
                $active === 'funds',
                fn (): bool => SectionNavigationService::canAccessClass(RoscaFundResource::class),
            ),
            static::makeNavAction(
                'navRoscaFundMembers',
                __('navigation.rosca_fund_members'),
                'heroicon-o-user-plus',
                fn (): string => RoscaFundMemberResource::getUrl('index'),
                $active === 'members',
                fn (): bool => SectionNavigationService::canAccessClass(RoscaFundMemberResource::class),
            ),
            static::makeNavAction(
                'navRoscaFundPayments',
                __('navigation.rosca_fund_payments'),
                'heroicon-o-table-cells',
                fn (): string => RoscaFundPaymentResource::getUrl('index'),
                $active === 'payments',
                fn (): bool => SectionNavigationService::canAccessClass(RoscaFundPaymentResource::class),
            ),
            static::makeNavAction(
                'navRoscaFundStatement',
                __('navigation.rosca_fund_statement'),
                'heroicon-o-chart-bar-square',
                fn (): string => RoscaFundStatement::getUrl(),
                $active === 'statement',
                fn (): bool => SectionNavigationService::canAccessClass(RoscaFundStatement::class),
            ),
            static::makeNavAction(
                'navRoscaFundPolicy',
                __('navigation.rosca_fund_policy'),
                'heroicon-o-scale',
                fn (): string => RoscaFundPolicyPage::getUrl(),
                $active === 'policy',
                fn (): bool => SectionNavigationService::canAccessClass(RoscaFundPolicyPage::class),
            ),
        ];
    }

    private static function makeNavAction(
        string $name,
        string $label,
        string $icon,
        Closure|string $url,
        bool $isActive,
        Closure|bool $visible,
    ): Action {
        $action = Action::make($name)
            ->label($label)
            ->icon($icon)
            ->url($url)
            ->visible($visible);

        if ($isActive) {
            return $action->color('primary');
        }

        return $action->color('gray')->outlined();
    }
}
