<?php

namespace App\Services\AI\Security;

use App\Models\Branch;
use App\Models\User;
use App\Services\AI\EmployeeNameMatcher;
use App\Services\CompanyAuthorizationService;

/**
 * Unified fail-closed authorization gate for Smart Import tool declarations and execution.
 * Guarantees identical decisions across direct registry calls, confirmed batches, and auto processing.
 */
final class SmartImportAuthorizationService
{
    private SmartImportToolCatalog $catalog;

    private SmartImportCompanyResolver $companyResolver;

    private ?CompanyAuthorizationService $auth;

    public function __construct(
        ?SmartImportToolCatalog $catalog = null,
        ?SmartImportCompanyResolver $companyResolver = null,
        ?CompanyAuthorizationService $auth = null,
    ) {
        $this->catalog = $catalog ?? new SmartImportToolCatalog;
        $this->companyResolver = $companyResolver ?? new SmartImportCompanyResolver;
        $this->auth = $auth;
    }

    /**
     * Authorize a tool invocation before any tool code or DB write runs.
     *
     * @param  array<string, mixed>  $arguments
     */
    public function authorizeToolExecution(
        string $toolName,
        array $arguments,
        ?User $actor = null,
    ): SmartImportAuthorizationDecision {
        $definition = $this->catalog->find($toolName);
        if ($definition === null || ! $definition->registered) {
            return SmartImportAuthorizationDecision::deny(
                'tool_not_registered',
                __('smart_import.service.tool_not_registered', ['tool' => $toolName]),
                $definition,
            );
        }

        if ($definition->isDisabled()) {
            $message = $toolName === 'disburse_payroll_salary'
                ? __('financial.errors.payroll_requires_approval_workflow')
                : ($definition->disabledReason ?? __('smart_import.service.tool_not_registered', ['tool' => $toolName]));

            return SmartImportAuthorizationDecision::deny('tool_disabled', $message, $definition);
        }

        if ($actor === null) {
            return SmartImportAuthorizationDecision::deny(
                'unauthenticated',
                __('smart_import.security.unauthenticated'),
                $definition,
            );
        }

        $auth = $this->companyAuth();
        $context = SmartImportUserContext::forUser($actor, $auth, fresh: true);

        if (! $context->isActive) {
            return SmartImportAuthorizationDecision::deny(
                'inactive_user',
                __('smart_import.security.inactive_user'),
                $definition,
            );
        }

        // These tools have a global permission but may still reference a company.
        if (in_array($definition->scope, [SmartImportToolScope::AUTHENTICATED_USER, SmartImportToolScope::GLOBAL_EXPLICIT], true)
            && ($toolName === 'create_ticket_record' || $toolName === 'create_owner_record' || $definition->group === 'funds')
            && isset($arguments['company_id'])) {
            $resolution = $this->companyResolver->resolve($context, $arguments);
            if (! $resolution->resolved) {
                return SmartImportAuthorizationDecision::deny('company_out_of_scope', __('smart_import.security.company_out_of_scope'), $definition);
            }
        }

        return match ($definition->scope) {
            SmartImportToolScope::AUTHENTICATED_USER => SmartImportAuthorizationDecision::allow($definition),
            SmartImportToolScope::GLOBAL_EXPLICIT => $this->authorizeGlobalExplicit($definition, $actor, $auth),
            SmartImportToolScope::OPTIONAL_COMPANY_CATALOG => $this->authorizeOptionalCatalog($definition, $context, $arguments, $auth),
            SmartImportToolScope::COMPANY_SCOPED => $this->authorizeCompanyScoped($definition, $context, $arguments, $auth),
            SmartImportToolScope::DISABLED => SmartImportAuthorizationDecision::deny(
                'tool_disabled',
                $definition->disabledReason ?? __('smart_import.service.tool_not_registered', ['tool' => $toolName]),
                $definition,
            ),
        };
    }

    /**
     * Return all Gemini-exposed tool names the actor is currently permitted to use.
     *
     * @return list<string>
     */
    public function allowedToolNamesForUser(?User $actor): array
    {
        if ($actor === null) {
            return [];
        }

        // Reuse one request snapshot for declarations. Writes still use live checks.
        $auth = $this->companyAuth();
        $actor = $actor->fresh();
        if (! $actor || $actor->status !== 'active') {
            return [];
        }
        $auth->invalidateCache($actor->id);

        $allowed = [];
        foreach ($this->catalog->exposedToGemini() as $name => $definition) {
            if ($this->canUseToolInGeneral($definition, $actor, $auth)) {
                $allowed[] = $name;
            }
        }

        return $allowed;
    }

    /**
     * Intersect an optional caller-provided tool list with the actor's allowed tools.
     *
     * @param  array<int, string>|null  $requestedTools
     * @return list<string>
     */
    public function filterAllowedToolNames(?User $actor, ?array $requestedTools = null): array
    {
        $allowed = $this->allowedToolNamesForUser($actor);

        if ($requestedTools === null) {
            return $allowed;
        }

        return array_values(array_intersect($allowed, $requestedTools));
    }

    private function authorizeGlobalExplicit(
        SmartImportToolDefinition $definition,
        User $actor,
        CompanyAuthorizationService $auth,
    ): SmartImportAuthorizationDecision {
        $permission = $definition->permission;
        if ($permission === null || $permission === '') {
            return SmartImportAuthorizationDecision::deny(
                'missing_permission_mapping',
                'Tool permission mapping is missing.',
                $definition,
            );
        }

        $permitted = $actor->isSuperAdmin()
            || ($permission === 'create_company'
                ? $auth->canCreateCompany($actor, fresh: true)
                : $auth->hasExplicitPermission($actor, $permission, fresh: true));

        if (! $permitted) {
            return SmartImportAuthorizationDecision::deny(
                'forbidden_global_permission',
                __('smart_import.security.forbidden_tool', ['permission' => $permission]),
                $definition,
            );
        }

        return SmartImportAuthorizationDecision::allow($definition);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function authorizeOptionalCatalog(
        SmartImportToolDefinition $definition,
        SmartImportUserContext $context,
        array $arguments,
        CompanyAuthorizationService $auth,
    ): SmartImportAuthorizationDecision {
        $permission = $definition->permission;
        if ($permission === null || $permission === '') {
            return SmartImportAuthorizationDecision::deny(
                'missing_permission_mapping',
                'Tool permission mapping is missing.',
                $definition,
            );
        }

        $resolution = $this->companyResolver->resolve($context, $arguments, required: false);
        if (! $resolution->resolved) {
            return SmartImportAuthorizationDecision::deny(
                $resolution->errorCode ?? 'company_resolution_failed',
                $resolution->message ?? 'Unable to resolve target company.',
                $definition,
            );
        }

        $permitted = $resolution->companyId === null
            ? $auth->canForOptionalCatalog($context->user, $permission, null, 'create', fresh: true)
            : $auth->can($context->user, $permission, $resolution->companyId, fresh: true, delegatedByPolicy: true);

        if (! $permitted) {
            return SmartImportAuthorizationDecision::deny(
                'forbidden_catalog_permission',
                __('smart_import.security.forbidden_tool', ['permission' => $permission]),
                $definition,
            );
        }

        return SmartImportAuthorizationDecision::allow($definition, $resolution->companyId);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function authorizeCompanyScoped(
        SmartImportToolDefinition $definition,
        SmartImportUserContext $context,
        array $arguments,
        CompanyAuthorizationService $auth,
    ): SmartImportAuthorizationDecision {
        $permission = $definition->permission;
        if ($permission === null || $permission === '') {
            return SmartImportAuthorizationDecision::deny(
                'missing_permission_mapping',
                'Tool permission mapping is missing.',
                $definition,
            );
        }

        $resolution = $this->companyResolver->resolve($context, $arguments, required: true);
        if (! $resolution->resolved || $resolution->companyId === null) {
            return SmartImportAuthorizationDecision::deny(
                $resolution->errorCode ?? 'company_required',
                $resolution->message ?? 'A target company must be specified.',
                $definition,
            );
        }

        $branchId = null;
        if ($context->restrictedBranchId !== null && ! in_array($resolution->companyId, $context->managedCompanyIds, true)) {
            if (in_array($definition->name, ['create_attendance_record', 'create_leave_record', 'create_employee_reward', 'create_payroll_record', 'create_installment_record', 'create_installment_payment'], true)) {
                $identifier = trim((string) ($arguments['employee_identifier'] ?? ''));
                $branchId = EmployeeNameMatcher::resolveEmployee($identifier, $resolution->companyId)?->branch_id;
            } elseif ($definition->name === 'create_attendance_device') {
                $branches = Branch::where('company_id', $resolution->companyId)
                    ->where('name', trim((string) ($arguments['branch_name'] ?? '')))->limit(2)->pluck('id');
                $branchId = $branches->count() === 1 ? $branches->first() : null;
            }
        }

        $permitted = $auth->can(
            $context->user,
            $permission,
            $resolution->companyId,
            fresh: true,
            branchId: $branchId,
            requireBranch: $definition->name === 'create_attendance_device',
            delegatedByPolicy: true,
        );

        if (! $permitted) {
            return SmartImportAuthorizationDecision::deny(
                'forbidden_company_permission',
                __('smart_import.security.forbidden_tool', ['permission' => $permission]),
                $definition,
            );
        }

        return SmartImportAuthorizationDecision::allow($definition, $resolution->companyId);
    }

    private function canUseToolInGeneral(
        SmartImportToolDefinition $definition,
        User $actor,
        CompanyAuthorizationService $auth,
    ): bool {
        return match ($definition->scope) {
            SmartImportToolScope::AUTHENTICATED_USER => true,
            SmartImportToolScope::GLOBAL_EXPLICIT => $definition->permission !== null && (
                $actor->isSuperAdmin()
                || ($definition->permission === 'create_company'
                    ? $auth->canCreateCompany($actor)
                    : $auth->hasExplicitPermission($actor, $definition->permission))
            ),
            SmartImportToolScope::OPTIONAL_COMPANY_CATALOG => $definition->permission !== null
                && $auth->canForOptionalCatalog($actor, $definition->permission, null, 'create'),
            SmartImportToolScope::COMPANY_SCOPED => $definition->permission !== null
                && $auth->canAccessAnyCompanyFor($actor, $definition->permission, delegatedByPolicy: true),
            SmartImportToolScope::DISABLED => false,
        };
    }

    private function companyAuth(): CompanyAuthorizationService
    {
        return $this->auth ?? app(CompanyAuthorizationService::class);
    }
}
