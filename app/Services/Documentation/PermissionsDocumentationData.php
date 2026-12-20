<?php

namespace App\Services\Documentation;

use App\Filament\Pages\SystemDocumentationPage;
use Throwable;

class PermissionsDocumentationData
{
    /**
     * Fixed whitelist of documentation module filter keys.
     *
     * @return array<string, array{key: string, label_key: string, section_id: string, badge_tone: string}>
     */
    public static function modules(): array
    {
        return [
            'organization' => [
                'key' => 'organization',
                'label_key' => 'documentation.permissions_guide.modules.organization',
                'section_id' => 'sec-permissions-organization',
                'badge_tone' => 'sky',
            ],
            'hr' => [
                'key' => 'hr',
                'label_key' => 'documentation.permissions_guide.modules.hr',
                'section_id' => 'sec-permissions-hr',
                'badge_tone' => 'indigo',
            ],
            'finance' => [
                'key' => 'finance',
                'label_key' => 'documentation.permissions_guide.modules.finance',
                'section_id' => 'sec-permissions-finance',
                'badge_tone' => 'emerald',
            ],
            'debts_installments' => [
                'key' => 'debts_installments',
                'label_key' => 'documentation.permissions_guide.modules.debts_installments',
                'section_id' => 'sec-permissions-debts',
                'badge_tone' => 'teal',
            ],
            'invoices_services' => [
                'key' => 'invoices_services',
                'label_key' => 'documentation.permissions_guide.modules.invoices_services',
                'section_id' => 'sec-permissions-invoices-services',
                'badge_tone' => 'cyan',
            ],
            'tasks' => [
                'key' => 'tasks',
                'label_key' => 'documentation.permissions_guide.modules.tasks',
                'section_id' => 'sec-permissions-tasks',
                'badge_tone' => 'blue',
            ],
            'contracts_letters' => [
                'key' => 'contracts_letters',
                'label_key' => 'documentation.permissions_guide.modules.contracts_letters',
                'section_id' => 'sec-permissions-contracts-letters',
                'badge_tone' => 'violet',
            ],
            'violations' => [
                'key' => 'violations',
                'label_key' => 'documentation.permissions_guide.modules.violations',
                'section_id' => 'sec-permissions-violations',
                'badge_tone' => 'rose',
            ],
            'directives_support' => [
                'key' => 'directives_support',
                'label_key' => 'documentation.permissions_guide.modules.directives_support',
                'section_id' => 'sec-permissions-directives-support',
                'badge_tone' => 'amber',
            ],
            'reports' => [
                'key' => 'reports',
                'label_key' => 'documentation.permissions_guide.modules.reports',
                'section_id' => 'sec-permissions-reports',
                'badge_tone' => 'slate',
            ],
            'catalogs' => [
                'key' => 'catalogs',
                'label_key' => 'documentation.permissions_guide.modules.catalogs',
                'section_id' => 'sec-permissions-catalogs',
                'badge_tone' => 'orange',
            ],
            'system_general' => [
                'key' => 'system_general',
                'label_key' => 'documentation.permissions_guide.modules.system_general',
                'section_id' => 'sec-permissions-system-general',
                'badge_tone' => 'gray',
            ],
        ];
    }

    public static function normalizeModule(?string $module): ?string
    {
        if ($module === null || trim($module) === '') {
            return null;
        }

        $normalized = trim($module);

        return array_key_exists($normalized, self::modules()) ? $normalized : null;
    }

    /**
     * Resolve the appropriate permissions matrix module filter for a given documentation group and sub-section.
     */
    public static function resolveModuleForGuide(?string $group, ?string $sub = null): ?string
    {
        $normalizedGroup = $group !== null ? trim($group) : '';
        $normalizedSub = $sub !== null ? trim($sub) : '';

        return match ($normalizedGroup) {
            'organization' => 'organization',
            'hr' => 'hr',
            'finance' => match (true) {
                in_array($normalizedSub, ['installments', 'installment-payments', 'debts', 'debt-collections'], true) => 'debts_installments',
                in_array($normalizedSub, ['rewards', 'employee-rewards'], true) => 'hr',
                in_array($normalizedSub, ['asset-funds', 'asset_funds', 'asset-fund-vouchers', 'asset-fund-statement'], true) => 'system_general',
                in_array($normalizedSub, ['service-transactions', 'services-tracking'], true) => 'invoices_services',
                default => 'finance',
            },
            'contracts' => match (true) {
                in_array($normalizedSub, ['invoices', 'service-transactions', 'services-tracking'], true) => 'invoices_services',
                in_array($normalizedSub, ['customers', 'beneficiaries', 'clients', 'services', 'service-prices', 'pricing'], true) => 'catalogs',
                default => 'contracts_letters',
            },
            'approvals' => match (true) {
                in_array($normalizedSub, ['service-transactions', 'services-tracking'], true) => 'invoices_services',
                in_array($normalizedSub, ['installments', 'installment-payments', 'debts', 'debt-collections'], true) => 'debts_installments',
                default => null,
            },
            'tasks' => 'tasks',
            'letters' => 'contracts_letters',
            'violations' => 'violations',
            'reports', 'performance' => 'reports',
            'funds', 'system' => 'system_general',
            default => null,
        };
    }

    /**
     * Build a safe, shareable URL to the permissions guide with an optional whitelisted module filter.
     */
    public static function guideUrl(?string $module = null, ?string $anchor = null): string
    {
        $validModule = self::normalizeModule($module);
        $params = ['activeGroup' => 'permissions'];

        if ($validModule !== null) {
            $params['permissionsModule'] = $validModule;
        }

        try {
            $url = SystemDocumentationPage::getUrl($params);
        } catch (Throwable) {
            $url = '/system-documentation-page?'.http_build_query($params);
        }

        if ($anchor !== null && preg_match('/^[a-zA-Z0-9\-_]+$/', $anchor) === 1) {
            $url .= '#'.$anchor;
        }

        return $url;
    }

    /**
     * Status badges legend metadata.
     *
     * @return array<string, array{key: string, label_key: string, icon: string, css: string}>
     */
    public static function statusMeta(): array
    {
        return [
            'managed' => [
                'key' => 'managed',
                'label_key' => 'documentation.permissions_guide.statuses.managed',
                'icon' => '✓',
                'css' => 'perm-status-managed',
            ],
            'explicit' => [
                'key' => 'explicit',
                'label_key' => 'documentation.permissions_guide.statuses.explicit',
                'icon' => '🔑',
                'css' => 'perm-status-explicit',
            ],
            'conditional' => [
                'key' => 'conditional',
                'label_key' => 'documentation.permissions_guide.statuses.conditional',
                'icon' => '⚠',
                'css' => 'perm-status-conditional',
            ],
            'denied' => [
                'key' => 'denied',
                'label_key' => 'documentation.permissions_guide.statuses.denied',
                'icon' => '⛔',
                'css' => 'perm-status-denied',
            ],
            'na' => [
                'key' => 'na',
                'label_key' => 'documentation.permissions_guide.statuses.na',
                'icon' => '—',
                'css' => 'perm-status-na',
            ],
        ];
    }

    /**
     * Verified resource comparison matrix (Owner vs Eligible Layer 3 Supervisor on the same company,
     * assuming no extra explicit Spatie permissions).
     *
     * @return list<array{
     *     id: string,
     *     module: string,
     *     name_key: string,
     *     equality: string,
     *     rows: list<array{
     *         actor: string,
     *         view_any: string,
     *         view: string,
     *         create: string,
     *         update: string,
     *         delete: string,
     *         special_key: string,
     *         reason_key: string,
     *     }>
     * }>
     */
    public static function matrixItems(): array
    {
        return [
            // 1. Organization
            [
                'id' => 'res-companies',
                'module' => 'organization',
                'name_key' => 'documentation.permissions_guide.matrix.companies.name',
                'equality' => 'different',
                'rows' => [
                    [
                        'actor' => 'owner',
                        'view_any' => 'managed',
                        'view' => 'managed',
                        'create' => 'managed',
                        'update' => 'managed',
                        'delete' => 'conditional',
                        'special_key' => 'documentation.permissions_guide.matrix.companies.owner_special',
                        'reason_key' => 'documentation.permissions_guide.matrix.companies.owner_reason',
                    ],
                    [
                        'actor' => 'supervisor',
                        'view_any' => 'managed',
                        'view' => 'managed',
                        'create' => 'explicit',
                        'update' => 'managed',
                        'delete' => 'explicit',
                        'special_key' => 'documentation.permissions_guide.matrix.companies.supervisor_special',
                        'reason_key' => 'documentation.permissions_guide.matrix.companies.supervisor_reason',
                    ],
                ],
            ],
            [
                'id' => 'res-branches',
                'module' => 'organization',
                'name_key' => 'documentation.permissions_guide.matrix.branches.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'managed',
                        'view' => 'managed',
                        'create' => 'managed',
                        'update' => 'managed',
                        'delete' => 'managed',
                        'special_key' => 'documentation.permissions_guide.matrix.branches.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.branches.reason',
                    ],
                ],
            ],
            [
                'id' => 'res-departments',
                'module' => 'organization',
                'name_key' => 'documentation.permissions_guide.matrix.departments.name',
                'equality' => 'different',
                'rows' => [
                    [
                        'actor' => 'owner',
                        'view_any' => 'managed',
                        'view' => 'managed',
                        'create' => 'conditional',
                        'update' => 'conditional',
                        'delete' => 'conditional',
                        'special_key' => 'documentation.permissions_guide.matrix.departments.owner_special',
                        'reason_key' => 'documentation.permissions_guide.matrix.departments.owner_reason',
                    ],
                    [
                        'actor' => 'supervisor',
                        'view_any' => 'explicit',
                        'view' => 'explicit',
                        'create' => 'explicit',
                        'update' => 'explicit',
                        'delete' => 'explicit',
                        'special_key' => 'documentation.permissions_guide.matrix.departments.supervisor_special',
                        'reason_key' => 'documentation.permissions_guide.matrix.departments.supervisor_reason',
                    ],
                ],
            ],
            [
                'id' => 'res-owners',
                'module' => 'organization',
                'name_key' => 'documentation.permissions_guide.matrix.owners.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'explicit',
                        'view' => 'explicit',
                        'create' => 'explicit',
                        'update' => 'explicit',
                        'delete' => 'explicit',
                        'special_key' => 'documentation.permissions_guide.matrix.owners.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.owners.reason',
                    ],
                ],
            ],

            // 2. Human Resources
            [
                'id' => 'res-saudi-employees',
                'module' => 'hr',
                'name_key' => 'documentation.permissions_guide.matrix.saudi_employees.name',
                'equality' => 'conditional',
                'rows' => [
                    [
                        'actor' => 'owner',
                        'view_any' => 'managed',
                        'view' => 'managed',
                        'create' => 'managed',
                        'update' => 'managed',
                        'delete' => 'managed',
                        'special_key' => 'documentation.permissions_guide.matrix.saudi_employees.owner_special',
                        'reason_key' => 'documentation.permissions_guide.matrix.saudi_employees.owner_reason',
                    ],
                    [
                        'actor' => 'supervisor',
                        'view_any' => 'managed',
                        'view' => 'managed',
                        'create' => 'conditional',
                        'update' => 'conditional',
                        'delete' => 'managed',
                        'special_key' => 'documentation.permissions_guide.matrix.saudi_employees.supervisor_special',
                        'reason_key' => 'documentation.permissions_guide.matrix.saudi_employees.supervisor_reason',
                    ],
                ],
            ],
            [
                'id' => 'res-foreign-employees',
                'module' => 'hr',
                'name_key' => 'documentation.permissions_guide.matrix.foreign_employees.name',
                'equality' => 'conditional',
                'rows' => [
                    [
                        'actor' => 'owner',
                        'view_any' => 'managed',
                        'view' => 'managed',
                        'create' => 'managed',
                        'update' => 'managed',
                        'delete' => 'managed',
                        'special_key' => 'documentation.permissions_guide.matrix.foreign_employees.owner_special',
                        'reason_key' => 'documentation.permissions_guide.matrix.foreign_employees.owner_reason',
                    ],
                    [
                        'actor' => 'supervisor',
                        'view_any' => 'managed',
                        'view' => 'managed',
                        'create' => 'conditional',
                        'update' => 'conditional',
                        'delete' => 'managed',
                        'special_key' => 'documentation.permissions_guide.matrix.foreign_employees.supervisor_special',
                        'reason_key' => 'documentation.permissions_guide.matrix.foreign_employees.supervisor_reason',
                    ],
                ],
            ],
            [
                'id' => 'res-temporary-employees',
                'module' => 'hr',
                'name_key' => 'documentation.permissions_guide.matrix.temporary_employees.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'managed',
                        'view' => 'managed',
                        'create' => 'managed',
                        'update' => 'managed',
                        'delete' => 'managed',
                        'special_key' => 'documentation.permissions_guide.matrix.temporary_employees.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.temporary_employees.reason',
                    ],
                ],
            ],
            [
                'id' => 'res-attendance',
                'module' => 'hr',
                'name_key' => 'documentation.permissions_guide.matrix.attendance.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'managed',
                        'view' => 'managed',
                        'create' => 'managed',
                        'update' => 'managed',
                        'delete' => 'managed',
                        'special_key' => 'documentation.permissions_guide.matrix.attendance.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.attendance.reason',
                    ],
                ],
            ],
            [
                'id' => 'res-attendance-devices',
                'module' => 'hr',
                'name_key' => 'documentation.permissions_guide.matrix.attendance_devices.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'managed',
                        'view' => 'managed',
                        'create' => 'managed',
                        'update' => 'managed',
                        'delete' => 'managed',
                        'special_key' => 'documentation.permissions_guide.matrix.attendance_devices.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.attendance_devices.reason',
                    ],
                ],
            ],
            [
                'id' => 'res-leaves',
                'module' => 'hr',
                'name_key' => 'documentation.permissions_guide.matrix.leaves.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'managed',
                        'view' => 'managed',
                        'create' => 'managed',
                        'update' => 'managed',
                        'delete' => 'managed',
                        'special_key' => 'documentation.permissions_guide.matrix.leaves.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.leaves.reason',
                    ],
                ],
            ],
            [
                'id' => 'res-employee-rewards',
                'module' => 'hr',
                'name_key' => 'documentation.permissions_guide.matrix.employee_rewards.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'managed',
                        'view' => 'managed',
                        'create' => 'managed',
                        'update' => 'managed',
                        'delete' => 'managed',
                        'special_key' => 'documentation.permissions_guide.matrix.employee_rewards.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.employee_rewards.reason',
                    ],
                ],
            ],

            // 3. Finance
            [
                'id' => 'res-payroll-records',
                'module' => 'finance',
                'name_key' => 'documentation.permissions_guide.matrix.payroll_records.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'managed',
                        'view' => 'managed',
                        'create' => 'managed',
                        'update' => 'managed',
                        'delete' => 'managed',
                        'special_key' => 'documentation.permissions_guide.matrix.payroll_records.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.payroll_records.reason',
                    ],
                ],
            ],
            [
                'id' => 'res-financial-approval-requests',
                'module' => 'finance',
                'name_key' => 'documentation.permissions_guide.matrix.financial_approval_requests.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'explicit',
                        'view' => 'explicit',
                        'create' => 'na',
                        'update' => 'na',
                        'delete' => 'na',
                        'special_key' => 'documentation.permissions_guide.matrix.financial_approval_requests.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.financial_approval_requests.reason',
                    ],
                ],
            ],
            [
                'id' => 'res-treasury-transactions',
                'module' => 'finance',
                'name_key' => 'documentation.permissions_guide.matrix.treasury_transactions.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'managed',
                        'view' => 'managed',
                        'create' => 'managed',
                        'update' => 'conditional',
                        'delete' => 'denied',
                        'special_key' => 'documentation.permissions_guide.matrix.treasury_transactions.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.treasury_transactions.reason',
                    ],
                ],
            ],
            [
                'id' => 'res-daily-journals',
                'module' => 'finance',
                'name_key' => 'documentation.permissions_guide.matrix.daily_journals.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'managed',
                        'view' => 'managed',
                        'create' => 'managed',
                        'update' => 'managed',
                        'delete' => 'managed',
                        'special_key' => 'documentation.permissions_guide.matrix.daily_journals.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.daily_journals.reason',
                    ],
                ],
            ],
            [
                'id' => 'res-pos-devices',
                'module' => 'finance',
                'name_key' => 'documentation.permissions_guide.matrix.pos_devices.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'managed',
                        'view' => 'managed',
                        'create' => 'managed',
                        'update' => 'managed',
                        'delete' => 'managed',
                        'special_key' => 'documentation.permissions_guide.matrix.pos_devices.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.pos_devices.reason',
                    ],
                ],
            ],
            [
                'id' => 'res-payment-collection-items',
                'module' => 'finance',
                'name_key' => 'documentation.permissions_guide.matrix.payment_collection_items.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'managed',
                        'view' => 'managed',
                        'create' => 'managed',
                        'update' => 'managed',
                        'delete' => 'managed',
                        'special_key' => 'documentation.permissions_guide.matrix.payment_collection_items.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.payment_collection_items.reason',
                    ],
                ],
            ],

            // 4. Debts & Installments
            [
                'id' => 'res-debts',
                'module' => 'debts_installments',
                'name_key' => 'documentation.permissions_guide.matrix.debts.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'managed',
                        'view' => 'managed',
                        'create' => 'managed',
                        'update' => 'managed',
                        'delete' => 'managed',
                        'special_key' => 'documentation.permissions_guide.matrix.debts.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.debts.reason',
                    ],
                ],
            ],
            [
                'id' => 'res-debt-collections',
                'module' => 'debts_installments',
                'name_key' => 'documentation.permissions_guide.matrix.debt_collections.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'managed',
                        'view' => 'managed',
                        'create' => 'managed',
                        'update' => 'managed',
                        'delete' => 'managed',
                        'special_key' => 'documentation.permissions_guide.matrix.debt_collections.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.debt_collections.reason',
                    ],
                ],
            ],
            [
                'id' => 'res-installments',
                'module' => 'debts_installments',
                'name_key' => 'documentation.permissions_guide.matrix.installments.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'managed',
                        'view' => 'managed',
                        'create' => 'managed',
                        'update' => 'managed',
                        'delete' => 'managed',
                        'special_key' => 'documentation.permissions_guide.matrix.installments.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.installments.reason',
                    ],
                ],
            ],
            [
                'id' => 'res-installment-payments',
                'module' => 'debts_installments',
                'name_key' => 'documentation.permissions_guide.matrix.installment_payments.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'managed',
                        'view' => 'managed',
                        'create' => 'managed',
                        'update' => 'managed',
                        'delete' => 'managed',
                        'special_key' => 'documentation.permissions_guide.matrix.installment_payments.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.installment_payments.reason',
                    ],
                ],
            ],

            // 5. Invoices & Services
            [
                'id' => 'res-invoices',
                'module' => 'invoices_services',
                'name_key' => 'documentation.permissions_guide.matrix.invoices.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'managed',
                        'view' => 'managed',
                        'create' => 'managed',
                        'update' => 'conditional',
                        'delete' => 'conditional',
                        'special_key' => 'documentation.permissions_guide.matrix.invoices.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.invoices.reason',
                    ],
                ],
            ],
            [
                'id' => 'res-service-transactions',
                'module' => 'invoices_services',
                'name_key' => 'documentation.permissions_guide.matrix.service_transactions.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'managed',
                        'view' => 'managed',
                        'create' => 'managed',
                        'update' => 'managed',
                        'delete' => 'managed',
                        'special_key' => 'documentation.permissions_guide.matrix.service_transactions.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.service_transactions.reason',
                    ],
                ],
            ],

            // 6. Tasks & Supervision
            [
                'id' => 'res-task-catalog',
                'module' => 'tasks',
                'name_key' => 'documentation.permissions_guide.matrix.task_catalog.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'explicit',
                        'view' => 'explicit',
                        'create' => 'explicit',
                        'update' => 'explicit',
                        'delete' => 'explicit',
                        'special_key' => 'documentation.permissions_guide.matrix.task_catalog.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.task_catalog.reason',
                    ],
                ],
            ],
            [
                'id' => 'res-task-assignments',
                'module' => 'tasks',
                'name_key' => 'documentation.permissions_guide.matrix.task_assignments.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'managed',
                        'view' => 'managed',
                        'create' => 'managed',
                        'update' => 'managed',
                        'delete' => 'managed',
                        'special_key' => 'documentation.permissions_guide.matrix.task_assignments.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.task_assignments.reason',
                    ],
                ],
            ],
            [
                'id' => 'res-supervision-shifts',
                'module' => 'tasks',
                'name_key' => 'documentation.permissions_guide.matrix.supervision_shifts.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'managed',
                        'view' => 'managed',
                        'create' => 'managed',
                        'update' => 'managed',
                        'delete' => 'managed',
                        'special_key' => 'documentation.permissions_guide.matrix.supervision_shifts.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.supervision_shifts.reason',
                    ],
                ],
            ],
            [
                'id' => 'res-weekly-notes',
                'module' => 'tasks',
                'name_key' => 'documentation.permissions_guide.matrix.weekly_notes.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'managed',
                        'view' => 'managed',
                        'create' => 'managed',
                        'update' => 'managed',
                        'delete' => 'managed',
                        'special_key' => 'documentation.permissions_guide.matrix.weekly_notes.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.weekly_notes.reason',
                    ],
                ],
            ],

            // 7. Contracts & Letters
            [
                'id' => 'res-offers',
                'module' => 'contracts_letters',
                'name_key' => 'documentation.permissions_guide.matrix.offers.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'managed',
                        'view' => 'managed',
                        'create' => 'managed',
                        'update' => 'managed',
                        'delete' => 'managed',
                        'special_key' => 'documentation.permissions_guide.matrix.offers.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.offers.reason',
                    ],
                ],
            ],
            [
                'id' => 'res-contract-vouchers',
                'module' => 'contracts_letters',
                'name_key' => 'documentation.permissions_guide.matrix.contract_vouchers.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'managed',
                        'view' => 'managed',
                        'create' => 'managed',
                        'update' => 'managed',
                        'delete' => 'managed',
                        'special_key' => 'documentation.permissions_guide.matrix.contract_vouchers.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.contract_vouchers.reason',
                    ],
                ],
            ],
            [
                'id' => 'res-contract-categories',
                'module' => 'contracts_letters',
                'name_key' => 'documentation.permissions_guide.matrix.contract_categories.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'managed',
                        'view' => 'conditional',
                        'create' => 'managed',
                        'update' => 'conditional',
                        'delete' => 'conditional',
                        'special_key' => 'documentation.permissions_guide.matrix.contract_categories.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.contract_categories.reason',
                    ],
                ],
            ],
            [
                'id' => 'res-official-letters',
                'module' => 'contracts_letters',
                'name_key' => 'documentation.permissions_guide.matrix.official_letters.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'managed',
                        'view' => 'managed',
                        'create' => 'managed',
                        'update' => 'managed',
                        'delete' => 'managed',
                        'special_key' => 'documentation.permissions_guide.matrix.official_letters.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.official_letters.reason',
                    ],
                ],
            ],

            // 8. Violations
            [
                'id' => 'res-violations',
                'module' => 'violations',
                'name_key' => 'documentation.permissions_guide.matrix.violations.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'managed',
                        'view' => 'managed',
                        'create' => 'managed',
                        'update' => 'managed',
                        'delete' => 'managed',
                        'special_key' => 'documentation.permissions_guide.matrix.violations.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.violations.reason',
                    ],
                ],
            ],
            [
                'id' => 'res-violation-transactions',
                'module' => 'violations',
                'name_key' => 'documentation.permissions_guide.matrix.violation_transactions.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'managed',
                        'view' => 'managed',
                        'create' => 'managed',
                        'update' => 'managed',
                        'delete' => 'managed',
                        'special_key' => 'documentation.permissions_guide.matrix.violation_transactions.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.violation_transactions.reason',
                    ],
                ],
            ],
            [
                'id' => 'res-violation-references',
                'module' => 'violations',
                'name_key' => 'documentation.permissions_guide.matrix.violation_references.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'explicit',
                        'view' => 'explicit',
                        'create' => 'explicit',
                        'update' => 'explicit',
                        'delete' => 'explicit',
                        'special_key' => 'documentation.permissions_guide.matrix.violation_references.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.violation_references.reason',
                    ],
                ],
            ],

            // 9. Directives & Support
            [
                'id' => 'res-directives',
                'module' => 'directives_support',
                'name_key' => 'documentation.permissions_guide.matrix.directives.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'managed',
                        'view' => 'conditional',
                        'create' => 'managed',
                        'update' => 'conditional',
                        'delete' => 'conditional',
                        'special_key' => 'documentation.permissions_guide.matrix.directives.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.directives.reason',
                    ],
                ],
            ],
            [
                'id' => 'res-directive-categories',
                'module' => 'directives_support',
                'name_key' => 'documentation.permissions_guide.matrix.directive_categories.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'explicit',
                        'view' => 'explicit',
                        'create' => 'explicit',
                        'update' => 'explicit',
                        'delete' => 'explicit',
                        'special_key' => 'documentation.permissions_guide.matrix.directive_categories.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.directive_categories.reason',
                    ],
                ],
            ],
            [
                'id' => 'res-tickets',
                'module' => 'directives_support',
                'name_key' => 'documentation.permissions_guide.matrix.tickets.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'managed',
                        'view' => 'conditional',
                        'create' => 'managed',
                        'update' => 'managed',
                        'delete' => 'managed',
                        'special_key' => 'documentation.permissions_guide.matrix.tickets.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.tickets.reason',
                    ],
                ],
            ],

            // 10. Reports
            [
                'id' => 'res-operational-dashboard',
                'module' => 'reports',
                'name_key' => 'documentation.permissions_guide.matrix.operational_dashboard.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'managed',
                        'view' => 'managed',
                        'create' => 'na',
                        'update' => 'na',
                        'delete' => 'na',
                        'special_key' => 'documentation.permissions_guide.matrix.operational_dashboard.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.operational_dashboard.reason',
                    ],
                ],
            ],
            [
                'id' => 'res-attendance-performance-reports',
                'module' => 'reports',
                'name_key' => 'documentation.permissions_guide.matrix.attendance_performance_reports.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'managed',
                        'view' => 'managed',
                        'create' => 'na',
                        'update' => 'na',
                        'delete' => 'na',
                        'special_key' => 'documentation.permissions_guide.matrix.attendance_performance_reports.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.attendance_performance_reports.reason',
                    ],
                ],
            ],
            [
                'id' => 'res-general-reports',
                'module' => 'reports',
                'name_key' => 'documentation.permissions_guide.matrix.general_reports.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'explicit',
                        'view' => 'explicit',
                        'create' => 'na',
                        'update' => 'na',
                        'delete' => 'na',
                        'special_key' => 'documentation.permissions_guide.matrix.general_reports.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.general_reports.reason',
                    ],
                ],
            ],

            // 11. Catalogs & Definitions
            [
                'id' => 'res-optional-catalogs',
                'module' => 'catalogs',
                'name_key' => 'documentation.permissions_guide.matrix.optional_catalogs.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'managed',
                        'view' => 'conditional',
                        'create' => 'managed',
                        'update' => 'conditional',
                        'delete' => 'conditional',
                        'special_key' => 'documentation.permissions_guide.matrix.optional_catalogs.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.optional_catalogs.reason',
                    ],
                ],
            ],
            [
                'id' => 'res-customers',
                'module' => 'catalogs',
                'name_key' => 'documentation.permissions_guide.matrix.customers.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'explicit',
                        'view' => 'explicit',
                        'create' => 'explicit',
                        'update' => 'explicit',
                        'delete' => 'explicit',
                        'special_key' => 'documentation.permissions_guide.matrix.customers.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.customers.reason',
                    ],
                ],
            ],

            // 12. System & Shared Funds
            [
                'id' => 'res-system-admin',
                'module' => 'system_general',
                'name_key' => 'documentation.permissions_guide.matrix.system_admin.name',
                'equality' => 'equal',
                'rows' => [
                    [
                        'actor' => 'both',
                        'view_any' => 'explicit',
                        'view' => 'explicit',
                        'create' => 'explicit',
                        'update' => 'explicit',
                        'delete' => 'explicit',
                        'special_key' => 'documentation.permissions_guide.matrix.system_admin.special',
                        'reason_key' => 'documentation.permissions_guide.matrix.system_admin.reason',
                    ],
                ],
            ],
            [
                'id' => 'res-shared-funds',
                'module' => 'system_general',
                'name_key' => 'documentation.permissions_guide.matrix.shared_funds.name',
                'equality' => 'conditional',
                'rows' => [
                    [
                        'actor' => 'owner',
                        'view_any' => 'explicit',
                        'view' => 'explicit',
                        'create' => 'explicit',
                        'update' => 'explicit',
                        'delete' => 'explicit',
                        'special_key' => 'documentation.permissions_guide.matrix.shared_funds.owner_special',
                        'reason_key' => 'documentation.permissions_guide.matrix.shared_funds.owner_reason',
                    ],
                    [
                        'actor' => 'supervisor',
                        'view_any' => 'explicit',
                        'view' => 'explicit',
                        'create' => 'explicit',
                        'update' => 'explicit',
                        'delete' => 'explicit',
                        'special_key' => 'documentation.permissions_guide.matrix.shared_funds.supervisor_special',
                        'reason_key' => 'documentation.permissions_guide.matrix.shared_funds.supervisor_reason',
                    ],
                ],
            ],
        ];
    }

    /**
     * Functional summary of the 23 special company management operations grouped into 8 operational families.
     *
     * @return list<array{id: string, module: string, title_key: string, desc_key: string, conditions_key: string, status: string}>
     */
    public static function specialOperations(): array
    {
        return [
            [
                'id' => 'sec-permissions-op-receipts-handover',
                'module' => 'invoices_services',
                'title_key' => 'documentation.permissions_guide.special_ops.receipts_handover.title',
                'desc_key' => 'documentation.permissions_guide.special_ops.receipts_handover.desc',
                'conditions_key' => 'documentation.permissions_guide.special_ops.receipts_handover.conditions',
                'status' => 'conditional',
            ],
            [
                'id' => 'sec-permissions-op-disbursements',
                'module' => 'invoices_services',
                'title_key' => 'documentation.permissions_guide.special_ops.disbursements.title',
                'desc_key' => 'documentation.permissions_guide.special_ops.disbursements.desc',
                'conditions_key' => 'documentation.permissions_guide.special_ops.disbursements.conditions',
                'status' => 'conditional',
            ],
            [
                'id' => 'sec-permissions-op-dashboard-tickets',
                'module' => 'directives_support',
                'title_key' => 'documentation.permissions_guide.special_ops.dashboard_tickets.title',
                'desc_key' => 'documentation.permissions_guide.special_ops.dashboard_tickets.desc',
                'conditions_key' => 'documentation.permissions_guide.special_ops.dashboard_tickets.conditions',
                'status' => 'managed',
            ],
            [
                'id' => 'sec-permissions-op-escalations',
                'module' => 'invoices_services',
                'title_key' => 'documentation.permissions_guide.special_ops.escalations.title',
                'desc_key' => 'documentation.permissions_guide.special_ops.escalations.desc',
                'conditions_key' => 'documentation.permissions_guide.special_ops.escalations.conditions',
                'status' => 'managed',
            ],
            [
                'id' => 'sec-permissions-op-batch-suspense-reverse',
                'module' => 'finance',
                'title_key' => 'documentation.permissions_guide.special_ops.batch_suspense_reverse.title',
                'desc_key' => 'documentation.permissions_guide.special_ops.batch_suspense_reverse.desc',
                'conditions_key' => 'documentation.permissions_guide.special_ops.batch_suspense_reverse.conditions',
                'status' => 'conditional',
            ],
            [
                'id' => 'sec-permissions-op-payroll-approvals',
                'module' => 'debts_installments',
                'title_key' => 'documentation.permissions_guide.special_ops.payroll_approvals.title',
                'desc_key' => 'documentation.permissions_guide.special_ops.payroll_approvals.desc',
                'conditions_key' => 'documentation.permissions_guide.special_ops.payroll_approvals.conditions',
                'status' => 'conditional',
            ],
            [
                'id' => 'sec-permissions-op-leaves',
                'module' => 'hr',
                'title_key' => 'documentation.permissions_guide.special_ops.leaves.title',
                'desc_key' => 'documentation.permissions_guide.special_ops.leaves.desc',
                'conditions_key' => 'documentation.permissions_guide.special_ops.leaves.conditions',
                'status' => 'managed',
            ],
            [
                'id' => 'sec-permissions-op-task-reviews',
                'module' => 'tasks',
                'title_key' => 'documentation.permissions_guide.special_ops.task_reviews.title',
                'desc_key' => 'documentation.permissions_guide.special_ops.task_reviews.desc',
                'conditions_key' => 'documentation.permissions_guide.special_ops.task_reviews.conditions',
                'status' => 'conditional',
            ],
        ];
    }

    /**
     * Practical scenario examples with hypothetical names.
     *
     * @return list<array{id: string, title_key: string, scenario_key: string, outcome_key: string, tone: string}>
     */
    public static function examples(): array
    {
        return [
            [
                'id' => 'ex-branch-coverage',
                'title_key' => 'documentation.permissions_guide.examples.branch_coverage.title',
                'scenario_key' => 'documentation.permissions_guide.examples.branch_coverage.scenario',
                'outcome_key' => 'documentation.permissions_guide.examples.branch_coverage.outcome',
                'tone' => 'sky',
            ],
            [
                'id' => 'ex-owner-plus-supervision',
                'title_key' => 'documentation.permissions_guide.examples.owner_plus_supervision.title',
                'scenario_key' => 'documentation.permissions_guide.examples.owner_plus_supervision.scenario',
                'outcome_key' => 'documentation.permissions_guide.examples.owner_plus_supervision.outcome',
                'tone' => 'indigo',
            ],
            [
                'id' => 'ex-payroll-vs-approval',
                'title_key' => 'documentation.permissions_guide.examples.payroll_vs_approval.title',
                'scenario_key' => 'documentation.permissions_guide.examples.payroll_vs_approval.scenario',
                'outcome_key' => 'documentation.permissions_guide.examples.payroll_vs_approval.outcome',
                'tone' => 'emerald',
            ],
            [
                'id' => 'ex-revoked-supervision',
                'title_key' => 'documentation.permissions_guide.examples.revoked_supervision.title',
                'scenario_key' => 'documentation.permissions_guide.examples.revoked_supervision.scenario',
                'outcome_key' => 'documentation.permissions_guide.examples.revoked_supervision.outcome',
                'tone' => 'amber',
            ],
            [
                'id' => 'ex-catalog-and-treasury',
                'title_key' => 'documentation.permissions_guide.examples.catalog_and_treasury.title',
                'scenario_key' => 'documentation.permissions_guide.examples.catalog_and_treasury.scenario',
                'outcome_key' => 'documentation.permissions_guide.examples.catalog_and_treasury.outcome',
                'tone' => 'rose',
            ],
        ];
    }

    /**
     * Exceptions and FAQ items.
     *
     * @return list<array{id: string, q_key: string, a_key: string}>
     */
    public static function exceptionsFaq(): array
    {
        return [
            [
                'id' => 'faq-company-lifecycle',
                'q_key' => 'documentation.permissions_guide.exceptions.company_lifecycle.q',
                'a_key' => 'documentation.permissions_guide.exceptions.company_lifecycle.a',
            ],
            [
                'id' => 'faq-department-structure',
                'q_key' => 'documentation.permissions_guide.exceptions.department_structure.q',
                'a_key' => 'documentation.permissions_guide.exceptions.department_structure.a',
            ],
            [
                'id' => 'faq-owners-customers',
                'q_key' => 'documentation.permissions_guide.exceptions.owners_customers.q',
                'a_key' => 'documentation.permissions_guide.exceptions.owners_customers.a',
            ],
            [
                'id' => 'faq-global-permissions',
                'q_key' => 'documentation.permissions_guide.exceptions.global_permissions.q',
                'a_key' => 'documentation.permissions_guide.exceptions.global_permissions.a',
            ],
            [
                'id' => 'faq-independent-approvals',
                'q_key' => 'documentation.permissions_guide.exceptions.independent_approvals.q',
                'a_key' => 'documentation.permissions_guide.exceptions.independent_approvals.a',
            ],
            [
                'id' => 'faq-treasury-hard-deny',
                'q_key' => 'documentation.permissions_guide.exceptions.treasury_hard_deny.q',
                'a_key' => 'documentation.permissions_guide.exceptions.treasury_hard_deny.a',
            ],
            [
                'id' => 'faq-ai-tools',
                'q_key' => 'documentation.permissions_guide.exceptions.ai_tools.q',
                'a_key' => 'documentation.permissions_guide.exceptions.ai_tools.a',
            ],
        ];
    }
}
