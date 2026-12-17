<?php

namespace App\Services\Performance;

use App\Models\User;
use Illuminate\Support\Arr;

class PerformanceAccessReport
{
    public static function build(User $user, array $preview, array $request, bool $includeData): array
    {
        $companies = self::companies($user, $preview);
        $questions = self::questions($preview);
        if (isset($request['section'])) {
            $section = $request['section'];
            abort_unless($includeData && ($questions[$section]['allowed'] ?? false), 403);

            return PerformanceAccessDetails::load($preview, $companies, $section, $request);
        }

        $permissions = $user->roles->map(fn ($role) => [
            'name' => $role->name,
            'grants' => $role->permissions->pluck('name')->sort()->values(),
        ]);
        $direct = $user->permissions->pluck('name')->sort()->values();
        foreach ($questions as $key => $question) {
            $questions[$key]['sources'] = $question['allowed']
                ? self::sources($user, $key, $direct->all(), $permissions->all())
                : [];
        }
        if ($includeData && $questions['employees']['allowed'] && ! $user->isSuperAdminOrOwner()) {
            $questions['employees']['metrics']['count'] = PerformanceAccessDetails::employees($preview, array_keys($companies))->count();
        }

        return [
            'preview' => $preview,
            'companies' => $companies,
            'questions' => $questions,
            'job' => $user->employee?->jobTitle?->name,
            'managed' => $user->employee?->managedDepartments()->pluck('name')->all() ?? [],
            'roles' => $permissions,
            'direct' => $direct,
        ];
    }

    private static function sources(User $user, string $key, array $direct, array $roles): array
    {
        if ($user->isSuperAdminOrOwner()) {
            return [__('preview.'.($user->isSuperAdmin() ? 'super_admin' : 'owner_access'))];
        }

        $grants = match ($key) {
            'employees', 'documents' => ['view_any_saudi_employee', 'view_any_foreign_employee'],
            'tasks', 'late_tasks' => ['view_any_task_assignment'],
            'deficiencies', 'late_deficiencies', 'services', 'completed', 'overdue' => ['view_any_service_transaction'],
            'tickets' => ['view_any_ticket', 'manage_tickets'],
            'attendance' => ['view_any_attendance'],
            'leaves' => ['view_any_leave'],
            'financial' => ['view_any_payroll_record'],
            default => [],
        };
        $sources = [];
        foreach ($grants as $grant) {
            $label = __('permissions.'.$grant);
            if (in_array($grant, $direct, true)) {
                $sources[] = __('preview.direct').' · '.$label;
            }
            foreach ($roles as $role) {
                if ($role['grants']->contains($grant)) {
                    $sources[] = $role['name'].' · '.$label;
                }
            }
        }

        return $sources;
    }

    private static function companies(User $user, array $preview): array
    {
        $dept = $user->employee?->department;
        $owned = $user->isOwner() ? array_map('intval', $user->getOwnedCompanyIds()) : [];
        $assigned = $dept && ! $dept->trashed() ? array_map('intval', $dept->getAssignedCompanyIds()) : [];
        $path = [];
        for ($node = $dept; $node && count($path) < 3; $node = $node->parent) {
            array_unshift($path, $node->name);
        }

        $selected = $preview['filters']['company_id'];
        $windows = collect($preview['scope']['supervisor_scope']['team_windows'])->groupBy('company');
        $companies = [];
        foreach ($preview['scope']['authorized_companies'] as $company) {
            $id = (int) $company['id'];
            if ($selected && ! in_array($id, $selected, true)) {
                continue;
            }

            $reasons = [];
            if ($user->isSuperAdmin()) {
                $reasons[] = __('preview.super_admin');
            } else {
                if (in_array($id, $owned, true)) {
                    $reasons[] = __('preview.owned');
                }
                if (! $user->isOwner() && (int) $user->company_id === $id) {
                    $reasons[] = __('preview.employment');
                }
                if (in_array($id, $assigned, true)) {
                    $reasons[] = __('preview.assigned', ['path' => implode(' / ', $path)]);
                }
            }

            $companies[$id] = [
                'name' => $company['trade_name'] ?: ($company['trade_name_en'] ?: '#'.$id),
                'reasons' => $reasons ?: [__('preview.unknown')],
                'windows' => $windows->get($id, collect())->all(),
            ];
        }

        return $companies;
    }

    private static function questions(array $p): array
    {
        $tabs = $p['tabs'];
        $ops = $tabs['operations']['statements_visibility'];
        $page = $p['access']['can_access_performance_page'];
        if ($p['data'] && ! $tabs['financial']['sub_sections']['treasury']) {
            $p['data']['financial']['treasury'] = null;
        }
        $available = [
            'violations' => $tabs['violations']['visible'],
            'employees' => $p['model_abilities']['employee'],
            'tasks' => $ops['tasks'],
            'late_tasks' => $ops['tasks'],
            'deficiencies' => $ops['deficiencies'],
            'late_deficiencies' => $ops['deficiencies'],
            'services' => $ops['services'],
            'completed' => $ops['services'],
            'overdue' => $ops['services'],
            'tickets' => $tabs['tickets']['visible'],
            ...$tabs['workforce']['sub_sections'],
            'documents' => $tabs['compliance']['visible'] && $tabs['compliance']['sub_sections']['employee_documents'],
            'licenses' => $tabs['compliance']['visible'] && $tabs['compliance']['sub_sections']['company_licenses_and_subscriptions'],
            'financial' => $tabs['financial']['visible'],
        ];

        $questions = [];
        foreach ($available as $key => $enabled) {
            $allowed = $page && $enabled;
            $questions[$key] = [
                'allowed' => $allowed,
                'reason' => ! $page ? 'no_page' : self::reason($key, $p, $allowed),
                'metrics' => $allowed && $p['data'] ? self::metrics($key, $p['data']) : [],
            ];
        }

        return $questions;
    }

    private static function reason(string $key, array $p, bool $allowed): string
    {
        $team = $p['access']['is_supervisor_viewer'];
        if (! $allowed) {
            return $team && in_array($key, ['violations', 'licenses'], true) ? 'team_denied' : 'permission_denied';
        }
        if (in_array($key, ['violations', 'tickets', 'licenses'], true)) {
            return 'company_scope';
        }
        if ($key === 'financial') {
            return 'money_scope';
        }

        return $team ? 'team_scope' : 'branch_scope';
    }

    public static function metrics(string $key, array $data): array
    {
        $stats = $data['operations']['overall_stats'] ?? null;
        $compliance = $data['compliance'] ?? [];
        $result = match ($key) {
            'employees' => ['count' => $stats->employees_count],
            'tasks' => ['count' => $stats->task_due_in_period],
            'late_tasks' => ['count' => $stats->task_overdue],
            'services' => ['count' => $stats->active_services],
            'completed' => ['count' => $stats->completed_services],
            'overdue' => ['count' => $stats->overdue_services],
            'deficiencies' => ['count' => $stats->open_deficiencies],
            'late_deficiencies' => ['count' => $data['operations']['performance_score']->deductions->firstWhere('key', 'overdue_deficiencies')?->count],
            'violations' => Arr::only($data['violations']['totals'], ['count', 'fully_paid_count', 'amount', 'paid', 'remaining']),
            'tickets' => $data['tickets']['totals'],
            'leaves', 'attendance' => $data['workforce'][$key],
            'documents' => Arr::dot(Arr::only($compliance, ['iqama', 'work_permits', 'insurance'])),
            'licenses' => Arr::dot(array_merge($compliance['licenses'] ?? [], $compliance['subscriptions'] ?? [])),
            'financial' => array_merge(Arr::except($data['financial']['treasury'] ?? [], ['branch_restricted']), ...array_values($data['financial']['groups'])),
        };

        return array_filter($result, 'is_numeric');
    }
}
