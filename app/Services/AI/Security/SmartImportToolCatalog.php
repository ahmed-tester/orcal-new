<?php

namespace App\Services\AI\Security;

use App\Services\AI\GeminiToolRegistry;
use App\Services\AI\Tools\CreateAttendanceDeviceTool;
use App\Services\AI\Tools\CreateAttendanceTool;
use App\Services\AI\Tools\CreateBranchTool;
use App\Services\AI\Tools\CreateCompanyTool;
use App\Services\AI\Tools\CreateCustomerTool;
use App\Services\AI\Tools\CreateDailyJournalTool;
use App\Services\AI\Tools\CreateDebtCollectionTool;
use App\Services\AI\Tools\CreateDebtTool;
use App\Services\AI\Tools\CreateDepartmentTool;
use App\Services\AI\Tools\CreateEmployeeRewardTool;
use App\Services\AI\Tools\CreateEmployeeTool;
use App\Services\AI\Tools\CreateFaqTool;
use App\Services\AI\Tools\CreateForeignEmployeeTool;
use App\Services\AI\Tools\CreateInstallmentPaymentTool;
use App\Services\AI\Tools\CreateInstallmentTool;
use App\Services\AI\Tools\CreateInstallmentTypeTool;
use App\Services\AI\Tools\CreateInvoiceTool;
use App\Services\AI\Tools\CreateInvoiceTypeTool;
use App\Services\AI\Tools\CreateJobTitleTool;
use App\Services\AI\Tools\CreateLeaveTool;
use App\Services\AI\Tools\CreateLeaveTypeTool;
use App\Services\AI\Tools\CreateLoanFundLoanTool;
use App\Services\AI\Tools\CreateLoanFundMemberTool;
use App\Services\AI\Tools\CreateLoanFundPaymentTool;
use App\Services\AI\Tools\CreateLoanFundTool;
use App\Services\AI\Tools\CreateOfferTool;
use App\Services\AI\Tools\CreateOwnerTool;
use App\Services\AI\Tools\CreatePaymentCollectionItemTool;
use App\Services\AI\Tools\CreatePayrollRecordTool;
use App\Services\AI\Tools\CreatePosDeviceTool;
use App\Services\AI\Tools\CreateRoscaFundMemberTool;
use App\Services\AI\Tools\CreateRoscaFundTool;
use App\Services\AI\Tools\CreateRoscaPaymentTool;
use App\Services\AI\Tools\CreateSaudiEmployeeTool;
use App\Services\AI\Tools\CreateServiceTool;
use App\Services\AI\Tools\CreateSupervisionShiftTool;
use App\Services\AI\Tools\CreateTaskTool;
use App\Services\AI\Tools\CreateTicketTool;
use App\Services\AI\Tools\CreateTreasuryTransactionTool;
use App\Services\AI\Tools\CreateUserTool;
use App\Services\AI\Tools\CreateViolationCategoryTool;
use App\Services\AI\Tools\CreateViolationRegulationTool;
use App\Services\AI\Tools\CreateViolationTool;
use App\Services\AI\Tools\CreateViolationTransactionTool;
use App\Services\AI\Tools\CreateViolationTypeTool;
use App\Services\AI\Tools\CreateWeeklyNoteTool;
use App\Services\AI\Tools\DisburseSalaryTool;
use InvalidArgumentException;
use LogicException;

/**
 * Authoritative security catalog for all Smart Import AI tools (45 registered + 2 unregistered exceptions).
 * Fail-closed: any tool name not present in this catalog is rejected.
 */
final class SmartImportToolCatalog
{
    /** @var array<string, SmartImportToolDefinition> */
    private array $definitions = [];

    public function __construct()
    {
        $seenClasses = [];

        foreach (self::blueprint() as $definition) {
            if (isset($this->definitions[$definition->name])) {
                throw new LogicException("Duplicate Smart Import tool name in catalog: {$definition->name}");
            }

            if (isset($seenClasses[$definition->toolClass])) {
                throw new LogicException("Duplicate Smart Import tool class in catalog: {$definition->toolClass}");
            }

            $seenClasses[$definition->toolClass] = true;
            $this->definitions[$definition->name] = $definition;
        }
    }

    /**
     * @return array<string, SmartImportToolDefinition>
     */
    public function all(): array
    {
        return $this->definitions;
    }

    public function find(string $toolName): ?SmartImportToolDefinition
    {
        return $this->definitions[$toolName] ?? null;
    }

    public function getOrFail(string $toolName): SmartImportToolDefinition
    {
        $definition = $this->find($toolName);
        if ($definition === null) {
            throw new InvalidArgumentException("Unknown Smart Import tool definition: {$toolName}");
        }

        return $definition;
    }

    /**
     * @return array<string, SmartImportToolDefinition>
     */
    public function registered(): array
    {
        return array_filter(
            $this->definitions,
            static fn (SmartImportToolDefinition $d): bool => $d->registered,
        );
    }

    /**
     * @return array<string, SmartImportToolDefinition>
     */
    public function exposedToGemini(): array
    {
        return array_filter(
            $this->definitions,
            static fn (SmartImportToolDefinition $d): bool => $d->registered && $d->exposedToGemini && ! $d->isDisabled(),
        );
    }

    /**
     * @return array<string, SmartImportToolDefinition>
     */
    public function unregisteredExceptions(): array
    {
        return array_filter(
            $this->definitions,
            static fn (SmartImportToolDefinition $d): bool => ! $d->registered,
        );
    }

    /**
     * Validate 1-to-1 parity between the live GeminiToolRegistry and this catalog.
     */
    public function validateAgainstRegistry(GeminiToolRegistry $registry): void
    {
        $registeredTools = $registry->getAllTools();
        $expectedRegistered = $this->registered();

        foreach ($registeredTools as $name => $tool) {
            $definition = $this->find($name);
            if ($definition === null) {
                throw new LogicException("Tool '{$name}' is registered in GeminiToolRegistry but missing from SmartImportToolCatalog.");
            }

            if (! $definition->registered) {
                throw new LogicException("Tool '{$name}' is marked unregistered in SmartImportToolCatalog but is registered in GeminiToolRegistry.");
            }

            if ($tool::class !== $definition->toolClass) {
                throw new LogicException("Tool '{$name}' class mismatch: expected {$definition->toolClass}, got ".$tool::class);
            }
        }

        foreach ($expectedRegistered as $name => $definition) {
            if (! isset($registeredTools[$name])) {
                throw new LogicException("Catalog expects tool '{$name}' to be registered in GeminiToolRegistry, but it is missing.");
            }
        }

        $declarations = $registry->getDeclarationsForGemini()[0]['function_declarations'] ?? [];
        $declaredNames = array_map(static fn (array $d): string => (string) ($d['name'] ?? ''), $declarations);

        foreach ($this->definitions as $name => $definition) {
            $isDeclared = in_array($name, $declaredNames, true);
            $shouldBeDeclared = $definition->registered && $definition->exposedToGemini && ! $definition->isDisabled();

            if ($isDeclared !== $shouldBeDeclared) {
                throw new LogicException(
                    "Gemini declaration visibility mismatch for '{$name}': expected ".($shouldBeDeclared ? 'exposed' : 'hidden').'.'
                );
            }
        }
    }

    /**
     * @return list<SmartImportToolDefinition>
     */
    private static function blueprint(): array
    {
        return [
            // --- HR & Employees ---
            new SmartImportToolDefinition('create_saudi_employee', CreateSaudiEmployeeTool::class, 'create_saudi_employee', SmartImportToolScope::COMPANY_SCOPED, 'hr'),
            new SmartImportToolDefinition('create_foreign_employee', CreateForeignEmployeeTool::class, 'create_foreign_employee', SmartImportToolScope::COMPANY_SCOPED, 'hr'),
            new SmartImportToolDefinition('create_attendance_record', CreateAttendanceTool::class, 'create_attendance', SmartImportToolScope::COMPANY_SCOPED, 'hr'),
            new SmartImportToolDefinition('create_attendance_device', CreateAttendanceDeviceTool::class, 'create_attendance_device', SmartImportToolScope::COMPANY_SCOPED, 'hr'),
            new SmartImportToolDefinition('create_leave_record', CreateLeaveTool::class, 'create_leave', SmartImportToolScope::COMPANY_SCOPED, 'hr'),
            new SmartImportToolDefinition('create_employee_reward', CreateEmployeeRewardTool::class, 'create_employee_reward', SmartImportToolScope::COMPANY_SCOPED, 'hr'),
            new SmartImportToolDefinition('create_branch_record', CreateBranchTool::class, 'create_branch', SmartImportToolScope::COMPANY_SCOPED, 'hr'),

            // --- Optional Company Catalogs ---
            new SmartImportToolDefinition('create_customer_record', CreateCustomerTool::class, 'create_customer', SmartImportToolScope::OPTIONAL_COMPANY_CATALOG, 'catalog'),
            new SmartImportToolDefinition('create_invoice_type', CreateInvoiceTypeTool::class, 'create_invoice_type', SmartImportToolScope::OPTIONAL_COMPANY_CATALOG, 'catalog'),
            new SmartImportToolDefinition('create_service_record', CreateServiceTool::class, 'create_service', SmartImportToolScope::OPTIONAL_COMPANY_CATALOG, 'catalog'),
            new SmartImportToolDefinition('create_installment_type', CreateInstallmentTypeTool::class, 'create_installment_type', SmartImportToolScope::OPTIONAL_COMPANY_CATALOG, 'catalog'),
            new SmartImportToolDefinition('create_leave_type', CreateLeaveTypeTool::class, 'create_leave_type', SmartImportToolScope::OPTIONAL_COMPANY_CATALOG, 'catalog'),
            new SmartImportToolDefinition('create_job_title_record', CreateJobTitleTool::class, 'create_job_title', SmartImportToolScope::OPTIONAL_COMPANY_CATALOG, 'catalog'),

            // --- Financial & Operations (Company Scoped) ---
            new SmartImportToolDefinition('create_treasury_transaction', CreateTreasuryTransactionTool::class, 'create_treasury_transaction', SmartImportToolScope::COMPANY_SCOPED, 'financial'),
            new SmartImportToolDefinition('create_payment_collection_item', CreatePaymentCollectionItemTool::class, 'create_payment_collection_item', SmartImportToolScope::COMPANY_SCOPED, 'financial'),
            new SmartImportToolDefinition('create_pos_device', CreatePosDeviceTool::class, 'create_pos_device', SmartImportToolScope::COMPANY_SCOPED, 'operations'),
            new SmartImportToolDefinition('create_violation_record', CreateViolationTool::class, 'create_violation', SmartImportToolScope::COMPANY_SCOPED, 'operations'),
            new SmartImportToolDefinition('create_violation_transaction', CreateViolationTransactionTool::class, 'create_violation_transaction', SmartImportToolScope::COMPANY_SCOPED, 'financial', requiresApprovalWorkflow: true),
            new SmartImportToolDefinition('create_invoice_record', CreateInvoiceTool::class, 'create_invoice', SmartImportToolScope::COMPANY_SCOPED, 'financial'),
            new SmartImportToolDefinition('create_installment_record', CreateInstallmentTool::class, 'create_installment', SmartImportToolScope::COMPANY_SCOPED, 'financial'),
            new SmartImportToolDefinition('create_installment_payment', CreateInstallmentPaymentTool::class, 'create_installment_payment', SmartImportToolScope::COMPANY_SCOPED, 'financial', requiresApprovalWorkflow: true),
            new SmartImportToolDefinition('create_payroll_record', CreatePayrollRecordTool::class, 'create_payroll_record', SmartImportToolScope::COMPANY_SCOPED, 'financial'),
            new SmartImportToolDefinition('create_daily_journal', CreateDailyJournalTool::class, 'create_daily_journal', SmartImportToolScope::COMPANY_SCOPED, 'operations'),
            new SmartImportToolDefinition('create_offer_record', CreateOfferTool::class, 'create_offer', SmartImportToolScope::COMPANY_SCOPED, 'operations'),
            new SmartImportToolDefinition('create_weekly_note_record', CreateWeeklyNoteTool::class, 'create_weekly_note', SmartImportToolScope::COMPANY_SCOPED, 'operations'),
            new SmartImportToolDefinition('create_debt_record', CreateDebtTool::class, 'create_debt', SmartImportToolScope::COMPANY_SCOPED, 'financial'),
            new SmartImportToolDefinition('create_debt_collection', CreateDebtCollectionTool::class, 'create_debt_collection', SmartImportToolScope::COMPANY_SCOPED, 'financial'),

            // --- Global / Sensitive Explicit Permissions ---
            new SmartImportToolDefinition('create_company_record', CreateCompanyTool::class, 'create_company', SmartImportToolScope::GLOBAL_EXPLICIT, 'sensitive'),
            new SmartImportToolDefinition('create_department_record', CreateDepartmentTool::class, 'create_department', SmartImportToolScope::GLOBAL_EXPLICIT, 'sensitive'),
            new SmartImportToolDefinition('create_owner_record', CreateOwnerTool::class, 'create_owner', SmartImportToolScope::GLOBAL_EXPLICIT, 'sensitive'),
            new SmartImportToolDefinition('create_user_record', CreateUserTool::class, 'create_admin', SmartImportToolScope::GLOBAL_EXPLICIT, 'sensitive'),
            new SmartImportToolDefinition('create_violation_category', CreateViolationCategoryTool::class, 'create_violation_category', SmartImportToolScope::GLOBAL_EXPLICIT, 'general'),
            new SmartImportToolDefinition('create_violation_type', CreateViolationTypeTool::class, 'create_violation_type', SmartImportToolScope::GLOBAL_EXPLICIT, 'general'),
            new SmartImportToolDefinition('create_violation_regulation', CreateViolationRegulationTool::class, 'create_violation_regulation', SmartImportToolScope::GLOBAL_EXPLICIT, 'general'),
            new SmartImportToolDefinition('create_task_record', CreateTaskTool::class, 'create_task', SmartImportToolScope::GLOBAL_EXPLICIT, 'general'),
            new SmartImportToolDefinition('create_faq_record', CreateFaqTool::class, 'create_faq', SmartImportToolScope::GLOBAL_EXPLICIT, 'general'),

            // --- Authenticated User ---
            new SmartImportToolDefinition('create_ticket_record', CreateTicketTool::class, null, SmartImportToolScope::AUTHENTICATED_USER, 'general'),

            // --- Shared / Non-Isolated Funds (Global Explicit) ---
            new SmartImportToolDefinition('create_loan_fund', CreateLoanFundTool::class, 'create_loan_fund', SmartImportToolScope::GLOBAL_EXPLICIT, 'funds'),
            new SmartImportToolDefinition('create_loan_fund_member', CreateLoanFundMemberTool::class, 'create_loan_fund_member', SmartImportToolScope::GLOBAL_EXPLICIT, 'funds'),
            new SmartImportToolDefinition('create_loan_fund_loan', CreateLoanFundLoanTool::class, 'create_loan_fund_loan', SmartImportToolScope::GLOBAL_EXPLICIT, 'funds'),
            new SmartImportToolDefinition('create_loan_fund_payment', CreateLoanFundPaymentTool::class, 'create_loan_fund_loan_payment', SmartImportToolScope::GLOBAL_EXPLICIT, 'funds'),
            new SmartImportToolDefinition('create_rosca_fund', CreateRoscaFundTool::class, 'create_rosca_fund', SmartImportToolScope::GLOBAL_EXPLICIT, 'funds'),
            new SmartImportToolDefinition('create_rosca_fund_member', CreateRoscaFundMemberTool::class, 'create_rosca_fund_member', SmartImportToolScope::GLOBAL_EXPLICIT, 'funds'),
            new SmartImportToolDefinition('create_rosca_payment', CreateRoscaPaymentTool::class, 'create_rosca_fund_payment', SmartImportToolScope::GLOBAL_EXPLICIT, 'funds'),

            // --- Disabled / Explicitly Rejected ---
            new SmartImportToolDefinition(
                name: 'disburse_payroll_salary',
                toolClass: DisburseSalaryTool::class,
                permission: null,
                scope: SmartImportToolScope::DISABLED,
                group: 'disabled',
                registered: true,
                exposedToGemini: false,
                requiresApprovalWorkflow: true,
                disabledReason: 'Direct salary disbursement is disabled; must go through FinancialApprovalService.',
            ),

            // --- Unregistered Legacy / Disabled Tool Files (explicitly cataloged for 47/47 coverage) ---
            new SmartImportToolDefinition(
                name: 'create_employee_record',
                toolClass: CreateEmployeeTool::class,
                permission: null,
                scope: SmartImportToolScope::DISABLED,
                group: 'disabled',
                registered: false,
                exposedToGemini: false,
                disabledReason: 'Superseded by create_saudi_employee and create_foreign_employee.',
            ),
            new SmartImportToolDefinition(
                name: 'create_supervision_shift',
                toolClass: CreateSupervisionShiftTool::class,
                permission: null,
                scope: SmartImportToolScope::DISABLED,
                group: 'disabled',
                registered: false,
                exposedToGemini: false,
                disabledReason: 'Temporarily disabled pending unified supervision schedule integration.',
            ),
        ];
    }
}
