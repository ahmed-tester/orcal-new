<?php

namespace App\Services\Operations;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class OperationsPermissionService
{
    /**
     * Get operational permissions and their translated display labels.
     *
     * @return array<string, string>
     */
    public static function getPermissions(): array
    {
        return [
            // 1. Receipts & Collection
            'record_service_receipt' => __('permissions.record_service_receipt'),
            'confirm_service_receipt' => __('permissions.confirm_service_receipt'),

            // 2. Cash Handover to Treasury
            'request_cash_handover' => __('permissions.request_cash_handover'),
            'confirm_cash_handover' => __('permissions.confirm_cash_handover'),

            // 3. Disbursements & Employee Reimbursements
            'record_service_disbursement' => __('permissions.record_service_disbursement'),
            'approve_self_paid_disbursement' => __('permissions.approve_self_paid_disbursement'),
            'pay_employee_reimbursement' => __('permissions.pay_employee_reimbursement'),

            // 4. Operational Control, Escalation & Reconciliation
            'view_operational_dashboard' => __('permissions.view_operational_dashboard'),
            'escalate_service_transaction' => __('permissions.escalate_service_transaction'),
            'resolve_service_escalation' => __('permissions.resolve_service_escalation'),
            'resolve_deficiency_task' => __('permissions.resolve_deficiency_task'),
            'manage_batch_deposits' => __('permissions.manage_batch_deposits'),
            'manage_suspense_amounts' => __('permissions.manage_suspense_amounts'),
            'reverse_financial_transaction' => __('permissions.reverse_financial_transaction'),
            'disburse_payroll_salary' => __('permissions.disburse_payroll_salary'),
            'submit_financial_request' => __('permissions.submit_financial_request'),
            'approve_violation_transaction' => __('permissions.approve_violation_transaction'),
            'view_financial_request' => __('permissions.view_financial_request'),
        ];
    }

    /**
     * Sync and assign operations workflow permissions across system roles.
     *
     * @return array{created_permissions: array<int, string>, roles_updated: array<string, array<int, string>>}
     */
    public static function syncPermissions(): array
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $permissions = static::getPermissions();
        $createdPermissions = [];

        foreach ($permissions as $name => $label) {
            Permission::firstOrCreate(
                ['name' => $name, 'guard_name' => 'web']
            );
            $createdPermissions[] = $name;
        }

        // Audit affected roles and direct grants before removing retired payroll manager permission (guard: web).
        $retiredSummary = static::retireLegacyPermission('approve_financial_request', 'web');

        $rolesUpdated = [];

        // Super Admin & General Manager Roles
        $superAdmins = Role::whereIn('name', ['مدير النظام', 'super_admin', 'Super Admin', 'مدير عام'])->get();
        foreach ($superAdmins as $superAdmin) {
            $superAdmin->givePermissionTo(array_keys($permissions));
            $rolesUpdated[$superAdmin->name] = array_keys($permissions);
        }

        // Operations Managers and Supervisors
        $opsRoles = Role::whereIn('name', ['مدير عمليات', 'مشرف عمليات'])->get();
        $opsPermissions = [
            'escalate_service_transaction',
            'resolve_service_escalation',
            'resolve_deficiency_task',
            'view_operational_dashboard',
            'manage_batch_deposits',
            'manage_suspense_amounts',
            'record_service_receipt',
            'confirm_service_receipt',
            'request_cash_handover',
            'confirm_cash_handover',
            'record_service_disbursement',
            'approve_self_paid_disbursement',
            'reverse_financial_transaction',
        ];

        foreach ($opsRoles as $opsRole) {
            $opsRole->givePermissionTo($opsPermissions);
            $rolesUpdated[$opsRole->name] = $opsPermissions;
        }

        // Finance & Accounting Roles
        $financeRoles = Role::whereIn('name', ['محاسب', 'محاسب مالي'])->get();
        $financePermissions = [
            'manage_batch_deposits',
            'manage_suspense_amounts',
            'view_operational_dashboard',
            'record_service_receipt',
            'confirm_service_receipt',
            'confirm_cash_handover',
            'approve_self_paid_disbursement',
            'pay_employee_reimbursement',
            'reverse_financial_transaction',
        ];

        foreach ($financeRoles as $finRole) {
            $finRole->givePermissionTo($financePermissions);
            $rolesUpdated[$finRole->name] = $financePermissions;
        }

        // Regular Employee Roles
        $empRoles = Role::whereIn('name', ['موظف'])->get();
        $empPermissions = [
            'escalate_service_transaction',
            'record_service_receipt',
            'request_cash_handover',
        ];

        foreach ($empRoles as $empRole) {
            $empRole->givePermissionTo($empPermissions);
            $rolesUpdated[$empRole->name] = $empPermissions;
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        return [
            'created_permissions' => $createdPermissions,
            'roles_updated' => $rolesUpdated,
            'retired_permissions' => $retiredSummary ? [$retiredSummary] : [],
        ];
    }

    /**
     * Audit affected roles and direct model grants before deleting a retired permission key.
     *
     * @return array<string, mixed>|null
     */
    protected static function retireLegacyPermission(string $permissionName, string $guardName = 'web'): ?array
    {
        $retiredPermission = Permission::query()
            ->where('name', $permissionName)
            ->where('guard_name', $guardName)
            ->first();

        if (! $retiredPermission) {
            return null;
        }

        $affectedRoles = $retiredPermission->roles()->pluck('name')->values()->all();
        $directGrants = DB::table(config('permission.table_names.model_has_permissions', 'model_has_permissions'))
            ->where('permission_id', $retiredPermission->id)
            ->get(['model_type', 'model_id'])
            ->map(fn ($row): array => ['model_type' => $row->model_type, 'model_id' => (int) $row->model_id])
            ->values()
            ->all();

        $summary = [
            'name' => $permissionName,
            'guard_name' => $guardName,
            'affected_roles' => $affectedRoles,
            'direct_grants' => $directGrants,
        ];

        Log::info('Retiring legacy permission during operations permission sync', $summary);

        $retiredPermission->delete();

        return $summary;
    }
}
