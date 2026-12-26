<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\AttendanceDevice;
use App\Models\Branch;
use App\Models\Company;
use App\Models\ContractCategory;
use App\Models\ContractVoucher;
use App\Models\Customer;
use App\Models\DailyJournal;
use App\Models\Debt;
use App\Models\DebtCollection;
use App\Models\Department;
use App\Models\Directives\Directive;
use App\Models\Employee;
use App\Models\EmployeeReward;
use App\Models\ForeignEmployee;
use App\Models\Installment;
use App\Models\InstallmentPayment;
use App\Models\InstallmentType;
use App\Models\Invoice;
use App\Models\InvoiceType;
use App\Models\JobTitle;
use App\Models\Leave;
use App\Models\LeaveType;
use App\Models\Offer;
use App\Models\OfficialLetter;
use App\Models\Owner;
use App\Models\PaymentCollectionItem;
use App\Models\Payroll\PayrollRecord;
use App\Models\PosDevice;
use App\Models\SaudiEmployee;
use App\Models\Service;
use App\Models\ServiceTransaction;
use App\Models\SupervisionShift;
use App\Models\TaskAssignment;
use App\Models\TaskAssignmentItem;
use App\Models\TemporaryEmployee;
use App\Models\Ticket;
use App\Models\TreasuryTransaction;
use App\Models\User;
use App\Models\Violation;
use App\Models\ViolationTransaction;
use App\Models\WeeklyNote;
use App\Services\Authorization\AuthorizationContextResolver;
use App\Services\Authorization\AuthorizationRequestCache;
use App\Services\Authorization\LivePermissionReader;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class CompanyAuthorizationService
{
    public const DEPT_OP_CHANGE_LINKS = 'change_department_links';

    public const DEPT_OP_CREATE_DEPARTMENT = 'create_department';

    public const DEPT_OP_CREATE_SAUDI_EMPLOYEE = 'create_saudi_employee';

    public const DEPT_OP_UPDATE_SAUDI_EMPLOYEE = 'update_saudi_employee';

    public const DEPT_OP_CREATE_FOREIGN_EMPLOYEE = 'create_foreign_employee';

    public const DEPT_OP_UPDATE_FOREIGN_EMPLOYEE = 'update_foreign_employee';

    /**
     * Exact single Spatie permission required per department/employee assignment operation.
     *
     * @var array<string, string>
     */
    public const DEPARTMENT_OPERATION_PERMISSIONS = [
        self::DEPT_OP_CHANGE_LINKS => 'update_department',
        self::DEPT_OP_CREATE_DEPARTMENT => 'create_department',
        self::DEPT_OP_CREATE_SAUDI_EMPLOYEE => 'create_saudi_employee',
        self::DEPT_OP_UPDATE_SAUDI_EMPLOYEE => 'update_saudi_employee',
        self::DEPT_OP_CREATE_FOREIGN_EMPLOYEE => 'create_foreign_employee',
        self::DEPT_OP_UPDATE_FOREIGN_EMPLOYEE => 'update_foreign_employee',
    ];

    /**
     * Group 1 (Deny-first): Independent workflow permissions that neither ownership
     * nor Layer 3 supervision grants. Always require explicit direct/role permission.
     *
     * @var list<string>
     */
    public const EXPLICIT_ONLY_PERMISSIONS = [
        'submit_financial_request',
        'approve_violation_transaction',
        'view_financial_request',
        'supervise_task_team',
        'view_all_employee_compensation',
    ];

    /**
     * Group 2 (Deny-first): Global/system/non-isolated permissions governed by
     * Decisions #1–#4 (2026-12-19). Never granted via ownership, supervision, or
     * delegatedByPolicy: true. Also covers dynamic prefixes via isSystemResetOrMailPermission().
     *
     * @var list<string>
     */
    public const GLOBAL_NON_DELEGATED_PERMISSIONS = [
        // Roles & admins/users
        'view_any_role', 'create_role', 'update_role', 'delete_role',
        'view_any_admin', 'create_admin', 'update_admin', 'delete_admin',
        // Settings & system tools
        'view_any_setting', 'create_setting', 'update_setting', 'delete_setting',
        'manage_settings', 'manage_translations', 'manage_smart_import',
        'view_notifications_report', 'reset_database',
        // Company lifecycle (Decision #2)
        'create_company', 'delete_company',
        // Departments (Decision #3)
        'view_any_department', 'create_department', 'update_department', 'delete_department',
        // Owners (Decision #4)
        'view_any_owner', 'create_owner', 'update_owner', 'delete_owner',
        // Shared/non-isolated funds
        'view_any_asset_fund', 'create_asset_fund', 'update_asset_fund', 'delete_asset_fund',
        'view_asset_fund_statement',
        'view_any_asset_fund_voucher', 'create_asset_fund_voucher', 'update_asset_fund_voucher', 'delete_asset_fund_voucher',
        'view_any_loan_fund', 'create_loan_fund', 'update_loan_fund', 'delete_loan_fund', 'view_loan_fund_policy', 'view_loan_fund_statement',
        'view_any_loan_fund_member', 'create_loan_fund_member', 'update_loan_fund_member', 'delete_loan_fund_member',
        'view_any_loan_fund_member_payment', 'create_loan_fund_member_payment', 'update_loan_fund_member_payment', 'delete_loan_fund_member_payment',
        'view_any_loan_fund_loan', 'create_loan_fund_loan', 'update_loan_fund_loan', 'delete_loan_fund_loan',
        'view_any_loan_fund_loan_payment', 'create_loan_fund_loan_payment', 'update_loan_fund_loan_payment', 'delete_loan_fund_loan_payment',
        'view_any_rosca_fund', 'create_rosca_fund', 'update_rosca_fund', 'delete_rosca_fund', 'view_rosca_fund_policy', 'view_rosca_fund_statement',
        'view_any_rosca_fund_member', 'create_rosca_fund_member', 'update_rosca_fund_member', 'delete_rosca_fund_member',
        'view_any_rosca_fund_payment', 'create_rosca_fund_payment', 'update_rosca_fund_payment', 'delete_rosca_fund_payment',
        // Global catalogs & content
        'view_any_customer', 'create_customer', 'update_customer', 'delete_customer',
        'view_any_directive_category', 'create_directive_category', 'update_directive_category', 'delete_directive_category',
        'view_any_violation_category', 'create_violation_category', 'update_violation_category', 'delete_violation_category',
        'view_any_violation_type', 'create_violation_type', 'update_violation_type', 'delete_violation_type',
        'view_any_violation_regulation', 'create_violation_regulation', 'update_violation_regulation', 'delete_violation_regulation',
        'view_any_faq', 'create_faq', 'update_faq', 'delete_faq',
        // Mail system
        'view_mail_inbox', 'reply_mail', 'manage_mail_rules', 'manage_mail_accounts',
        'run_mail_sync', 'review_mail', 'delete_mail',
    ];

    /**
     * Group 3: Non-policy operational string permissions scoped to a company/record
     * and shared equally between actual owners and eligible Layer 3 supervisors.
     *
     * @var list<string>
     */
    public const COMPANY_MANAGEMENT_OPERATIONS = [
        'record_service_receipt',
        'confirm_service_receipt',
        'request_cash_handover',
        'confirm_cash_handover',
        'record_service_disbursement',
        'approve_self_paid_disbursement',
        'pay_employee_reimbursement',
        'view_operational_dashboard',
        'escalate_service_transaction',
        'resolve_service_escalation',
        'resolve_deficiency_task',
        'manage_batch_deposits',
        'manage_suspense_amounts',
        'reverse_financial_transaction',
        'disburse_payroll_salary',
        'manage_tickets',
        'approve_debt_collection',
        'approve_installment_payment',
        'approve_service_transaction',
        'override_leave_balance',
        'change_leave_status',
        'review_task_assignment',
        'extend_task_assignment_due_date',
    ];

    /**
     * Operations that act at the whole-company level and do not require a branch_id
     * when evaluated against an integer company_id context.
     *
     * @var list<string>
     */
    public const COMPANY_LEVEL_OPERATIONS = [
        'view_operational_dashboard',
        'manage_tickets',
        'view_any_company',
        'update_company',
        'create_branch',
        'view_any_violation',
        'create_violation',
        'update_violation',
        'delete_violation',
        'view_any_violation_transaction',
        'create_violation_transaction',
        'update_violation_transaction',
        'view_any_ticket',
        'create_ticket',
        'update_ticket',
        'delete_ticket',
        'view_any_service',
        'create_service',
        'update_service',
        'delete_service',
        'view_any_job_title',
        'create_job_title',
        'update_job_title',
        'delete_job_title',
        'view_any_invoice_type',
        'create_invoice_type',
        'update_invoice_type',
        'delete_invoice_type',
        'view_any_installment_type',
        'create_installment_type',
        'update_installment_type',
        'delete_installment_type',
        'view_any_leave_type',
        'create_leave_type',
        'update_leave_type',
        'delete_leave_type',
        'view_any_offer',
        'create_offer',
        'update_offer',
        'delete_offer',
        'view_any_official_letter',
        'create_official_letter',
        'update_official_letter',
        'delete_official_letter',
        'view_any_contract_voucher',
        'create_contract_voucher',
        'update_contract_voucher',
        'delete_contract_voucher',
    ];

    /**
     * Catalog models whose table carries a nullable company_id column.
     *
     * @var list<class-string<Model>>
     */
    public const OPTIONAL_COMPANY_CATALOG_MODELS = [
        Service::class,
        JobTitle::class,
        InvoiceType::class,
        InstallmentType::class,
        LeaveType::class,
    ];

    /**
     * Catalog models with no company_id column (global references only).
     *
     * @var list<class-string<Model>>
     */
    public const GLOBAL_ONLY_CATALOG_MODELS = [
        Customer::class,
    ];

    /**
     * Group 4: Default view permission(s) per company-managed model, used ONLY when
     * no explicit operation permission is passed by the caller (e.g. HasCompanyScope).
     * Kept separate from COMPANY_MANAGEMENT_OPERATIONS.
     *
     * @var array<class-string<Model>, list<string>>
     */
    public const MODEL_DEFAULT_VIEW_PERMISSIONS = [
        Company::class => ['view_any_company'],
        Branch::class => ['view_any_branch'],
        Employee::class => ['view_any_saudi_employee', 'view_any_foreign_employee'],
        SaudiEmployee::class => ['view_any_saudi_employee'],
        ForeignEmployee::class => ['view_any_foreign_employee'],
        TemporaryEmployee::class => ['view_any_temporary_employee', 'view_any_employee', 'view_any_saudi_employee'],
        Attendance::class => ['view_any_attendance'],
        AttendanceDevice::class => ['view_any_attendance_device'],
        Leave::class => ['view_any_leave'],
        EmployeeReward::class => ['view_any_employee_reward'],
        PayrollRecord::class => ['view_any_payroll_record'],
        PaymentCollectionItem::class => ['view_any_payment_collection_item'],
        PosDevice::class => ['view_any_pos_device'],
        DailyJournal::class => ['view_any_daily_journal'],
        TreasuryTransaction::class => ['view_any_treasury_transaction'],
        Invoice::class => ['view_any_invoice'],
        Debt::class => ['view_any_debt'],
        DebtCollection::class => ['view_any_debt_collection'],
        Installment::class => ['view_any_installment'],
        InstallmentPayment::class => ['view_any_installment_payment'],
        ServiceTransaction::class => ['view_any_service_transaction'],
        Offer::class => ['view_any_offer'],
        OfficialLetter::class => ['view_any_official_letter'],
        ContractVoucher::class => ['view_any_contract_voucher', 'view_any_offer'],
        ContractCategory::class => ['manage_contract_categories'],
        SupervisionShift::class => ['view_any_supervision_shift'],
        Violation::class => ['view_any_violation'],
        ViolationTransaction::class => ['view_any_violation_transaction'],
        TaskAssignment::class => ['view_any_task_assignment'],
        TaskAssignmentItem::class => ['view_any_task_assignment'],
        WeeklyNote::class => ['view_any_weekly_note'],
        Directive::class => ['view_any_directive'],
        Ticket::class => ['view_any_ticket'],
        Service::class => ['view_any_service'],
        JobTitle::class => ['view_any_job_title'],
        InvoiceType::class => ['view_any_invoice_type'],
        InstallmentType::class => ['view_any_installment_type'],
        LeaveType::class => ['view_any_leave_type'],
    ];

    /** @var array<string, true>|null */
    protected ?array $modelDefaultViewPermissionsSet = null;

    public function __construct(
        protected Layer3CompanySupervisionService $supervisionService,
        protected AuthorizationRequestCache $cache,
        protected LivePermissionReader $permissionReader,
        protected AuthorizationContextResolver $contextResolver,
    ) {}

    public function invalidateCache(?int $userId = null): void
    {
        $this->cache->invalidate($userId);
    }

    /**
     * Unique sorted union of owned companies and currently eligible Layer 3 supervised companies.
     *
     * @return list<int>
     */
    public function managedCompanyIds(User $user, bool $fresh = false): array
    {
        $resolvedUser = $this->resolveActiveUser($user, $fresh);
        if (! $resolvedUser) {
            return [];
        }

        return $this->managedCompanyIdsForResolved($resolvedUser, $fresh);
    }

    public function hasAnyManagedCompany(User $user, bool $fresh = false): bool
    {
        return $this->managedCompanyIds($user, $fresh) !== [];
    }

    public function managesCompany(User $user, ?int $companyId, bool $fresh = false): bool
    {
        if ($companyId === null || $companyId <= 0) {
            return false;
        }

        return in_array($companyId, $this->managedCompanyIds($user, $fresh), true);
    }

    public function canAccessAllBranchesForCompany(User $user, ?int $companyId, bool $fresh = false): bool
    {
        $resolvedUser = $this->resolveActiveUser($user, $fresh);
        if (! $resolvedUser) {
            return false;
        }

        if ($resolvedUser->isSuperAdmin()) {
            return true;
        }

        $employee = $fresh ? $this->loadEmployeeSnapshot($resolvedUser) : null;

        if ($companyId !== null && $companyId > 0 && in_array($companyId, $this->managedCompanyIdsForResolved($resolvedUser, $fresh, $employee), true)) {
            return true;
        }

        return $this->restrictedBranchIdForResolved($resolvedUser, $fresh, $employee) === null;
    }

    /**
     * Check whether the user holds a Spatie permission directly or through a role,
     * bypassing Gate::before. Fresh checks query the Spatie tables directly without
     * flushing the global Spatie permission cache.
     */
    public function hasExplicitPermission(User $user, string $permission, bool $fresh = false): bool
    {
        if ($permission === '') {
            return false;
        }

        $userId = (int) $user->getKey();
        if (! $fresh && $userId > 0 && isset($this->cache->explicitPermissions[$userId][$permission])) {
            return $this->cache->explicitPermissions[$userId][$permission];
        }

        $resolvedUser = $this->resolveActiveUser($user, $fresh);
        if (! $resolvedUser) {
            return false;
        }

        return $this->hasExplicitPermissionForResolved($resolvedUser, $permission, $fresh);
    }

    public function resolveCompanyId(Model $record, bool $fresh = false): ?int
    {
        return $this->contextResolver->resolveCompanyId($record, $fresh);
    }

    public function resolveBranchId(Model $record, bool $fresh = false): ?int
    {
        return $this->contextResolver->resolveBranchId($record, $fresh);
    }

    public function isGlobalOrSystemPermission(string $permission): bool
    {
        return in_array($permission, self::GLOBAL_NON_DELEGATED_PERMISSIONS, true)
            || $this->isSystemResetOrMailPermission($permission);
    }

    public function isSystemResetOrMailPermission(string $permission): bool
    {
        return str_starts_with($permission, 'reset_')
            || str_ends_with($permission, '_mail')
            || str_starts_with($permission, 'manage_mail_');
    }

    public function isCompanyManagementOperation(string $permission, bool $delegatedByPolicy = false): bool
    {
        if ($permission === '') {
            return false;
        }

        // Deny-first: independent and global/system permissions can NEVER be delegated.
        if (in_array($permission, self::EXPLICIT_ONLY_PERMISSIONS, true)
            || $this->isGlobalOrSystemPermission($permission)) {
            return false;
        }

        if ($delegatedByPolicy
            || in_array($permission, self::COMPANY_MANAGEMENT_OPERATIONS, true)
            || $this->isModelDefaultViewPermission($permission)) {
            return true;
        }

        return false;
    }

    /**
     * Unified decision point for company-management actions and scoped string permissions.
     * Never uses $user->can() internally to avoid Spatie Gate::before short-circuiting.
     */
    public function can(
        User $user,
        string $permission,
        Model|int|null $context = null,
        bool $fresh = false,
        ?int $branchId = null,
        bool $delegatedByPolicy = false,
        bool $requireBranch = false,
    ): bool {
        $resolvedUser = $this->resolveActiveUser($user, $fresh);
        if (! $resolvedUser) {
            return false;
        }

        if ($resolvedUser->isSuperAdmin()) {
            return true;
        }

        $isManagedOp = $this->isCompanyManagementOperation($permission, $delegatedByPolicy);

        if ($context === null) {
            if ($isManagedOp) {
                return false;
            }

            if (in_array($permission, self::EXPLICIT_ONLY_PERMISSIONS, true)
                || $this->isGlobalOrSystemPermission($permission)) {
                return $this->hasExplicitPermissionForResolved($resolvedUser, $permission, $fresh);
            }

            return false;
        }

        $resolved = $this->contextResolver->resolveForDecision($context, $fresh, $branchId);
        if (! $resolved['ok'] || $resolved['company_id'] === null) {
            return false;
        }

        $companyId = $resolved['company_id'];
        $effectiveBranchId = $resolved['effective_branch_id'];
        $sourceRecord = $resolved['source_record'];

        // Share a single freshly loaded employee snapshot across eligibility/scope/branch checks.
        $employeeSnapshot = $fresh ? $this->loadEmployeeSnapshot($resolvedUser) : null;

        if ($isManagedOp && in_array($companyId, $this->managedCompanyIdsForResolved($resolvedUser, $fresh, $employeeSnapshot), true)) {
            return true;
        }

        if (! $this->hasExplicitPermissionForResolved($resolvedUser, $permission, $fresh)) {
            return false;
        }

        $accessibleIds = $this->accessibleCompanyIdsForResolved($resolvedUser, $fresh, $employeeSnapshot);
        if (! in_array($companyId, $accessibleIds, true)) {
            return false;
        }

        $userBranchId = $this->restrictedBranchIdForResolved($resolvedUser, $fresh, $employeeSnapshot);
        if ($userBranchId !== null) {
            if ($effectiveBranchId === null && $sourceRecord !== null) {
                $effectiveBranchId = $this->extractBranchIdFromSource($sourceRecord, $fresh);
                if ($effectiveBranchId !== null && ! $this->isBranchInCompany($effectiveBranchId, $companyId, $fresh)) {
                    return false;
                }
            }

            if ($effectiveBranchId !== null) {
                return $userBranchId === $effectiveBranchId;
            }

            if ($this->requiresBranchProof($permission, $sourceRecord ?? $context, $requireBranch)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Enforce live authorization before sensitive writes. Always uses fresh: true.
     *
     * @throws AuthorizationException
     */
    public function authorize(
        User $user,
        string $permission,
        Model|int|null $context = null,
        ?int $branchId = null,
        bool $delegatedByPolicy = false,
        bool $requireBranch = false,
    ): void {
        if (! $this->can(
            $user,
            $permission,
            $context,
            fresh: true,
            branchId: $branchId,
            delegatedByPolicy: $delegatedByPolicy,
            requireBranch: $requireBranch,
        )) {
            throw new AuthorizationException(__('financial.errors.unauthorized_action'));
        }
    }

    public function canAccessAnyCompanyFor(
        User $user,
        string $permission,
        bool $fresh = false,
        bool $delegatedByPolicy = false,
    ): bool {
        $resolvedUser = $this->resolveActiveUser($user, $fresh);
        if (! $resolvedUser) {
            return false;
        }

        if ($resolvedUser->isSuperAdmin()) {
            return true;
        }

        $isManagedOp = $this->isCompanyManagementOperation($permission, $delegatedByPolicy);
        $employeeSnapshot = $fresh ? $this->loadEmployeeSnapshot($resolvedUser) : null;

        if ($isManagedOp && $this->managedCompanyIdsForResolved($resolvedUser, $fresh, $employeeSnapshot) !== []) {
            return true;
        }

        if (! $this->hasExplicitPermissionForResolved($resolvedUser, $permission, $fresh)) {
            return false;
        }

        if (! $isManagedOp) {
            return true;
        }

        return $this->accessibleCompanyIdsForResolved($resolvedUser, $fresh, $employeeSnapshot) !== [];
    }

    /**
     * Optional-company catalogs (Service, JobTitle, InvoiceType, InstallmentType, LeaveType)
     * and global-only catalogs (Customer).
     * Never treats deleted, missing, unloaded, or unresolvable records as global references.
     */
    public function canForOptionalCatalog(
        User $user,
        string $permission,
        ?Model $record,
        string $ability,
        bool $fresh = false,
    ): bool {
        $resolvedUser = $this->resolveActiveUser($user, $fresh);
        if (! $resolvedUser) {
            return false;
        }

        if ($resolvedUser->isSuperAdmin()) {
            return true;
        }

        if ($record === null) {
            return in_array($ability, ['viewAny', 'create'], true)
                ? $this->canAccessAnyCompanyFor($resolvedUser, $permission, $fresh, delegatedByPolicy: true)
                : false;
        }

        $recordClass = $record::class;

        if (in_array($recordClass, self::GLOBAL_ONLY_CATALOG_MODELS, true)) {
            if ($record->exists && $fresh && ! $record::query()->whereKey($record->getKey())->exists()) {
                return false;
            }

            return $this->hasExplicitPermissionForResolved($resolvedUser, $permission, $fresh);
        }

        if (! in_array($recordClass, self::OPTIONAL_COMPANY_CATALOG_MODELS, true)) {
            return false;
        }

        if ($record->exists) {
            $needsReload = $fresh || ! array_key_exists('company_id', $record->getAttributes());
            $source = $needsReload ? $record::query()->find($record->getKey()) : $record;

            // Deleted or missing record must NEVER fall back to the global-reference branch.
            if (! $source instanceof Model) {
                return false;
            }

            $rawCompanyId = $source->getAttribute('company_id');
            if ($rawCompanyId === null) {
                return $this->hasExplicitPermissionForResolved($resolvedUser, $permission, $fresh);
            }

            if (is_numeric($rawCompanyId) && (int) $rawCompanyId > 0) {
                return $this->can($resolvedUser, $permission, $source, $fresh, delegatedByPolicy: true);
            }

            return false;
        }

        if (! array_key_exists('company_id', $record->getAttributes())) {
            return false;
        }

        $rawCompanyId = $record->getAttribute('company_id');
        if ($rawCompanyId === null) {
            return $this->hasExplicitPermissionForResolved($resolvedUser, $permission, $fresh);
        }

        if (is_numeric($rawCompanyId) && (int) $rawCompanyId > 0) {
            return $this->can($resolvedUser, $permission, (int) $rawCompanyId, $fresh, delegatedByPolicy: true);
        }

        return false;
    }

    /**
     * Directive authorization verifying ALL recipients (including unlinked/unknown recipients).
     */
    public function canForDirective(
        User $user,
        string $permission,
        Directive $directive,
        bool $fresh = false,
    ): bool {
        $resolvedUser = $this->resolveActiveUser($user, $fresh);
        if (! $resolvedUser) {
            return false;
        }

        if ($resolvedUser->isSuperAdmin()) {
            return true;
        }

        $source = $fresh && $directive->exists
            ? Directive::query()->find($directive->getKey())
            : $directive;

        if (! $source instanceof Directive) {
            return false;
        }

        if ((int) $source->created_by === (int) $resolvedUser->id) {
            return true;
        }

        $recipients = $source->recipients()->with('employee:id,company_id')->get();
        if ($recipients->isEmpty()) {
            return false;
        }

        $recipientCompanyIds = [];
        foreach ($recipients as $recipient) {
            $employee = $fresh
                ? ($recipient->employee_id ? Employee::query()->select(['id', 'company_id'])->find($recipient->employee_id) : null)
                : $recipient->employee;

            $companyId = ($employee && is_numeric($employee->company_id)) ? (int) $employee->company_id : null;
            if ($companyId === null || $companyId <= 0) {
                return false;
            }

            $recipientCompanyIds[] = $companyId;
        }

        $uniqueCompanyIds = array_values(array_unique($recipientCompanyIds));
        $employeeSnapshot = $fresh ? $this->loadEmployeeSnapshot($resolvedUser) : null;
        $managedIds = $this->managedCompanyIdsForResolved($resolvedUser, $fresh, $employeeSnapshot);
        if (array_diff($uniqueCompanyIds, $managedIds) === []) {
            return true;
        }

        if (! $this->hasExplicitPermissionForResolved($resolvedUser, $permission, $fresh)) {
            return false;
        }

        $accessibleIds = $this->accessibleCompanyIdsForResolved($resolvedUser, $fresh, $employeeSnapshot);

        return array_diff($uniqueCompanyIds, $accessibleIds) === [];
    }

    /**
     * Decision #2 (2026-12-19): Supervision alone never grants company creation.
     */
    public function canCreateCompany(User $user, bool $fresh = false): bool
    {
        $resolvedUser = $this->resolveActiveUser($user, $fresh);
        if (! $resolvedUser) {
            return false;
        }

        return $resolvedUser->isSuperAdmin()
            || $resolvedUser->isOwner()
            || $this->hasExplicitPermissionForResolved($resolvedUser, 'create_company', $fresh);
    }

    /**
     * Decision #2 (2026-12-19): Authorization for deleting a company entity.
     * Supervision alone never grants company deletion. Empty-company integrity
     * enforcement remains in CompanyDeletionService::deleteIfEmpty().
     */
    public function canDeleteCompany(User $user, Company $company, bool $fresh = false): bool
    {
        $resolvedUser = $this->resolveActiveUser($user, $fresh);
        if (! $resolvedUser) {
            return false;
        }

        $companyId = (int) $company->getKey();
        if ($companyId <= 0) {
            return false;
        }

        $target = $fresh ? Company::query()->find($companyId) : $company;
        if (! $target instanceof Company) {
            return false;
        }

        if ($resolvedUser->isSuperAdmin()) {
            return true;
        }

        if ($resolvedUser->isOwner() && in_array($companyId, $this->ownedCompanyIdsForResolved($resolvedUser, $fresh), true)) {
            return true;
        }

        $employeeSnapshot = $fresh ? $this->loadEmployeeSnapshot($resolvedUser) : null;

        return $this->hasExplicitPermissionForResolved($resolvedUser, 'delete_company', $fresh)
            && in_array($companyId, $this->accessibleCompanyIdsForResolved($resolvedUser, $fresh, $employeeSnapshot), true);
    }

    /**
     * Decision #3 (2026-12-19): Assigning/changing Layer 3 department links or employee placement.
     * Enforces exact single operation permission, Layer 3 restriction, union of previous + target
     * companies, and blocks self-assignment and self-department-link expansion.
     *
     * @param  array<int, int|string>  $targetCompanyIds
     * @param  array<int, int|string>  $previousCompanyIds
     */
    public function canManageDepartmentAssignment(
        User $actor,
        array $targetCompanyIds,
        ?int $targetEmployeeUserId = null,
        bool $fresh = false,
        string $operation = self::DEPT_OP_CHANGE_LINKS,
        array $previousCompanyIds = [],
        int $departmentLayer = 3,
        ?int $targetDepartmentId = null,
    ): bool {
        $resolvedActor = $this->resolveActiveUser($actor, $fresh);
        if (! $resolvedActor) {
            return false;
        }

        if ($resolvedActor->isSuperAdmin()) {
            return true;
        }

        // Layers 1 and 2 are strictly Super Admin only.
        if ($departmentLayer < 3) {
            return false;
        }

        if ($targetEmployeeUserId !== null && $targetEmployeeUserId === (int) $resolvedActor->id) {
            return false;
        }

        $employeeSnapshot = $fresh ? $this->loadEmployeeSnapshot($resolvedActor) : $this->getLoadedOrQueriedEmployee($resolvedActor);

        if ($targetDepartmentId !== null
            && $employeeSnapshot instanceof Employee
            && ! $employeeSnapshot->trashed()
            && $employeeSnapshot->department_id
            && (int) $employeeSnapshot->department_id === $targetDepartmentId) {
            return false;
        }

        $normalizedTarget = Layer3CompanySupervisionService::normalizeIds($targetCompanyIds);
        $affected = Layer3CompanySupervisionService::normalizeIds(array_merge($previousCompanyIds, $targetCompanyIds));
        if ($affected === []) {
            return false;
        }

        if (in_array($operation, [self::DEPT_OP_CHANGE_LINKS, self::DEPT_OP_CREATE_DEPARTMENT], true)
            && $normalizedTarget === []) {
            return false;
        }

        $ownedIds = $this->ownedCompanyIdsForResolved($resolvedActor, $fresh);
        if ($resolvedActor->isOwner() && array_diff($affected, $ownedIds) === []) {
            return true;
        }

        $requiredPermission = self::DEPARTMENT_OPERATION_PERMISSIONS[$operation] ?? null;
        if ($requiredPermission === null) {
            return false;
        }

        if (! $this->hasExplicitPermissionForResolved($resolvedActor, $requiredPermission, $fresh)) {
            return false;
        }

        $accessibleIds = $this->accessibleCompanyIdsForResolved($resolvedActor, $fresh, $employeeSnapshot);

        return $accessibleIds !== [] && array_diff($affected, $accessibleIds) === [];
    }

    /**
     * @param  string|array<int, string>  $ability
     */
    public function scopeForAbility(
        Builder $query,
        User $user,
        string|array $ability,
        ?string $companyColumn = null,
        ?string $branchColumn = null,
        ?string $employeeRelation = null,
        bool $delegatedByPolicy = false,
    ): Builder {
        return CompanyAccessScopeService::applyManagedOrBranchScope(
            $query,
            $user,
            $ability,
            $companyColumn,
            $branchColumn,
            $employeeRelation,
            $delegatedByPolicy,
        );
    }

    /**
     * @return list<string>
     */
    public function resolveDefaultViewPermissionsForModel(Model $model): array
    {
        return self::MODEL_DEFAULT_VIEW_PERMISSIONS[$model::class] ?? [];
    }

    public function isOptionalCompanyCatalogModel(string $modelClass): bool
    {
        return in_array($modelClass, self::OPTIONAL_COMPANY_CATALOG_MODELS, true)
            || $modelClass === ContractCategory::class;
    }

    /**
     * @return list<int>
     */
    public function ownedCompanyIds(User $user, bool $fresh = false): array
    {
        $resolvedUser = $this->resolveActiveUser($user, $fresh);
        if (! $resolvedUser) {
            return [];
        }

        return $this->ownedCompanyIdsForResolved($resolvedUser, $fresh);
    }

    /**
     * @return list<int>
     */
    public function accessibleCompanyIds(User $user, bool $fresh = false): array
    {
        $resolvedUser = $this->resolveActiveUser($user, $fresh);
        if (! $resolvedUser) {
            return [];
        }

        return $this->accessibleCompanyIdsForResolved($resolvedUser, $fresh);
    }

    public function restrictedBranchId(User $user, bool $fresh = false): ?int
    {
        $resolvedUser = $this->resolveActiveUser($user, $fresh);
        if (! $resolvedUser) {
            return null;
        }

        return $this->restrictedBranchIdForResolved($resolvedUser, $fresh);
    }

    /**
     * @return list<int>
     */
    protected function managedCompanyIdsForResolved(User $resolvedUser, bool $fresh, ?Employee $employeeSnapshot = null): array
    {
        $userId = (int) $resolvedUser->getKey();
        if (! $fresh && $userId > 0 && array_key_exists($userId, $this->cache->managedCompanies)) {
            return $this->cache->managedCompanies[$userId];
        }

        $owned = $this->ownedCompanyIdsForResolved($resolvedUser, $fresh);
        $supervised = $this->supervisionService->supervisedCompanyIdsFor($resolvedUser, $fresh, $employeeSnapshot);

        $merged = Layer3CompanySupervisionService::normalizeIds(array_merge($owned, $supervised));

        if ($userId > 0) {
            $this->cache->managedCompanies[$userId] = $merged;
        }

        return $merged;
    }

    /**
     * @return list<int>
     */
    protected function ownedCompanyIdsForResolved(User $resolvedUser, bool $fresh): array
    {
        $userId = (int) $resolvedUser->getKey();
        if (! $fresh && $userId > 0 && array_key_exists($userId, $this->cache->ownedCompanies)) {
            return $this->cache->ownedCompanies[$userId];
        }

        if (! $resolvedUser->isOwner()) {
            if ($userId > 0) {
                $this->cache->ownedCompanies[$userId] = [];
            }

            return [];
        }

        $ids = $this->hasTable('owners')
            ? Owner::query()->where('user_id', $resolvedUser->getKey())->pluck('company_id')->all()
            : $resolvedUser->getOwnedCompanyIds();

        $normalized = Layer3CompanySupervisionService::normalizeIds($ids);

        if ($userId > 0) {
            $this->cache->ownedCompanies[$userId] = $normalized;
        }

        return $normalized;
    }

    /**
     * @return list<int>
     */
    protected function accessibleCompanyIdsForResolved(User $resolvedUser, bool $fresh, ?Employee $employeeSnapshot = null): array
    {
        $userId = (int) $resolvedUser->getKey();
        if (! $fresh && $userId > 0 && array_key_exists($userId, $this->cache->accessibleCompanies)) {
            return $this->cache->accessibleCompanies[$userId];
        }

        if ($resolvedUser->isSuperAdmin()) {
            $ids = Layer3CompanySupervisionService::normalizeIds(Company::query()->pluck('id')->all());
            if ($userId > 0) {
                $this->cache->accessibleCompanies[$userId] = $ids;
            }

            return $ids;
        }

        $employee = $employeeSnapshot;
        if ($employee === null && $this->hasTable('employees')) {
            $employee = $fresh
                ? $this->loadEmployeeSnapshot($resolvedUser)
                : $this->getLoadedOrQueriedEmployee($resolvedUser);
        }

        $ids = [];
        if ($resolvedUser->isOwner()) {
            $ids = $this->ownedCompanyIdsForResolved($resolvedUser, $fresh);
        } elseif ($employee instanceof Employee && ! $employee->trashed() && $employee->company_id) {
            $ids[] = (int) $employee->company_id;
        }

        if ($this->hasTable('departments') && $employee instanceof Employee && ! $employee->trashed() && $employee->department_id) {
            $department = Department::query()->find($employee->department_id);
            if ($department instanceof Department && ! $department->trashed()) {
                $ids = array_merge($ids, $department->getAssignedCompanyIds());
            }
        }

        $normalized = Layer3CompanySupervisionService::normalizeIds($ids);

        if ($userId > 0) {
            $this->cache->accessibleCompanies[$userId] = $normalized;
        }

        return $normalized;
    }

    protected function restrictedBranchIdForResolved(User $resolvedUser, bool $fresh, ?Employee $employeeSnapshot = null): ?int
    {
        $userId = (int) $resolvedUser->getKey();
        if (! $fresh && $userId > 0 && array_key_exists($userId, $this->cache->restrictedBranch)) {
            return $this->cache->restrictedBranch[$userId];
        }

        if ($resolvedUser->isSuperAdmin()
            || $this->hasExplicitPermissionForResolved($resolvedUser, 'view_any_branch', $fresh)) {
            if ($userId > 0) {
                $this->cache->restrictedBranch[$userId] = null;
            }

            return null;
        }

        $branchId = null;
        if ($this->hasTable('employees')) {
            $employee = $employeeSnapshot ?? ($fresh
                ? $this->loadEmployeeSnapshot($resolvedUser)
                : $this->getLoadedOrQueriedEmployee($resolvedUser));

            if ($employee instanceof Employee && ! $employee->trashed() && is_numeric($employee->branch_id) && (int) $employee->branch_id > 0) {
                $branchId = (int) $employee->branch_id;
            }
        }

        if ($userId > 0) {
            $this->cache->restrictedBranch[$userId] = $branchId;
        }

        return $branchId;
    }

    protected function hasExplicitPermissionForResolved(User $resolvedUser, string $permission, bool $fresh): bool
    {
        return $this->permissionReader->hasExplicitPermission($resolvedUser, $permission, $fresh);
    }

    protected function extractCompanyIdFromSource(Model $source, bool $fresh): ?int
    {
        return $this->contextResolver->extractCompanyIdFromSource($source, $fresh);
    }

    protected function extractBranchIdFromSource(Model $source, bool $fresh): ?int
    {
        return $this->contextResolver->extractBranchIdFromSource($source, $fresh);
    }

    protected function isBranchInCompany(int $branchId, int $companyId, bool $fresh = false): bool
    {
        return $this->contextResolver->isBranchInCompany($branchId, $companyId, $fresh);
    }

    protected function requiresBranchProof(string $permission, Model|int $context, bool $explicitRequireBranch = false): bool
    {
        if ($explicitRequireBranch) {
            return true;
        }

        if ($context instanceof Company) {
            return false;
        }

        if ($context instanceof Branch && ! $context->exists) {
            return false;
        }

        if ($context instanceof Model) {
            if ($context instanceof Branch) {
                return true;
            }

            if ($context instanceof DebtCollection
                || $context instanceof InstallmentPayment
                || $context instanceof TaskAssignmentItem) {
                return true;
            }

            return $this->hasColumn($context->getTable(), 'branch_id')
                || method_exists($context, 'employee');
        }

        if (in_array($permission, self::COMPANY_LEVEL_OPERATIONS, true)) {
            return false;
        }

        if (in_array($permission, self::COMPANY_MANAGEMENT_OPERATIONS, true)) {
            return true;
        }

        foreach ([
            '_invoice',
            '_branch',
            '_employee',
            '_saudi_employee',
            '_foreign_employee',
            '_attendance',
            '_leave',
            '_payroll_record',
            '_payment_collection_item',
            '_debt',
            '_debt_collection',
            '_installment',
            '_installment_payment',
            '_service_transaction',
            '_task_assignment',
            '_daily_journal',
            '_pos_device',
            '_treasury_transaction',
            '_employee_reward',
        ] as $suffix) {
            if (str_ends_with($permission, $suffix)) {
                return true;
            }
        }

        return false;
    }

    protected function isModelDefaultViewPermission(string $permission): bool
    {
        if ($this->modelDefaultViewPermissionsSet === null) {
            $set = [];
            foreach (self::MODEL_DEFAULT_VIEW_PERMISSIONS as $permissions) {
                foreach ($permissions as $perm) {
                    $set[$perm] = true;
                }
            }
            $this->modelDefaultViewPermissionsSet = $set;
        }

        return isset($this->modelDefaultViewPermissionsSet[$permission]);
    }

    protected function resolveActiveUser(User $user, bool $fresh): ?User
    {
        return $this->cache->resolveActiveUser($user, $fresh);
    }

    protected function loadEmployeeSnapshot(User $resolvedUser): ?Employee
    {
        if (! $this->hasTable('employees')) {
            return null;
        }

        $query = Employee::query()->where('user_id', $resolvedUser->getKey());
        if ($this->hasTable('employee_details')) {
            $query->with('details:id,employee_id,nationality');
        }

        return $query->first();
    }

    protected function getLoadedOrQueriedEmployee(User $resolvedUser): ?Employee
    {
        if ($resolvedUser->relationLoaded('employee')) {
            $loaded = $resolvedUser->getRelation('employee');

            return $loaded instanceof Employee ? $loaded : null;
        }

        return $this->loadEmployeeSnapshot($resolvedUser);
    }

    protected function hasTable(string $table): bool
    {
        return $this->cache->hasTable($table);
    }

    protected function hasColumn(string $table, string $column): bool
    {
        return $this->cache->hasColumn($table, $column);
    }
}
