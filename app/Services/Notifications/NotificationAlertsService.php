<?php

namespace App\Services\Notifications;

use App\Enums\LeaveStatus;
use App\Enums\TaskStatus;
use App\Enums\ViolationPaymentStatus;
use App\Enums\ViolationStage;
use App\Models\Company;
use App\Models\Debt;
use App\Models\Employee;
use App\Models\EmployeeDetail;
use App\Models\Invoice;
use App\Models\Leave;
use App\Models\ServiceTransaction;
use App\Models\TaskAssignmentItem;
use App\Models\Violation;
use App\Services\CompanyFormService;
use App\Services\Panel\FilterBarService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class NotificationAlertsService
{
    /**
     * Fetch all active alerts (documents expiry, tasks, invoices, violations) within an alert window.
     */
    public function getActiveAlerts(
        ?string $category = null,
        mixed $urgency = null,
        ?string $search = null,
        mixed $documentType = null,
        ?string $targetType = null,
        mixed $companyId = null,
        ?string $dateFrom = null,
        ?string $dateTo = null
    ): Collection {
        $alerts = collect();
        $now = Carbon::today();
        $horizonDate = $now->copy()->addDays(90);

        try {
            // 1. Employee Documents Expiry
            $details = EmployeeDetail::with(['employee.user', 'employee.company', 'employee.jobTitle'])->get();

            foreach ($details as $detail) {
                $employee = $detail->employee;
                if (! $employee || ($employee->status && $employee->status->value !== 'active')) {
                    continue;
                }

                $empName = $employee->user?->name ?? __('notifications.alerts.employee_fallback', ['id' => $employee->id]);
                $empPhone = $employee->user?->phone ?? $detail->emergency_contact_phone;
                $notifiable = $employee->user ?? $employee;
                $empCompanyId = $employee->company_id;
                $empCompanyName = $employee->company?->trade_name;

                // A) Iqama / Residency
                if ($detail->iqama_expiry) {
                    $expiry = Carbon::parse($detail->iqama_expiry);
                    if ($expiry->lessThanOrEqualTo($horizonDate)) {
                        $alerts->push($this->formatAlert(
                            id: 'iqama_'.$detail->id,
                            category: 'documents',
                            type: 'iqama',
                            typeLabel: __('notifications.alerts.expiry_label', ['document' => __('notifications.documents.iqama')]),
                            title: $empName,
                            subtitle: __('notifications.alerts.iqama_subtitle', ['number' => $detail->iqama_number ?? '—']),
                            dueDate: $expiry,
                            notifiable: $notifiable,
                            recipientName: $empName,
                            recipientPhone: $empPhone,
                            companyName: $empCompanyName,
                            companyId: $empCompanyId,
                            isCompany: false
                        ));
                    }
                }

                // B) Passport
                if ($detail->passport_expiry) {
                    $expiry = Carbon::parse($detail->passport_expiry);
                    if ($expiry->lessThanOrEqualTo($horizonDate)) {
                        $alerts->push($this->formatAlert(
                            id: 'passport_'.$detail->id,
                            category: 'documents',
                            type: 'passport',
                            typeLabel: __('notifications.alerts.expiry_label', ['document' => __('notifications.documents.passport')]),
                            title: $empName,
                            subtitle: __('notifications.alerts.passport_subtitle', ['number' => $detail->passport_number ?? '—']),
                            dueDate: $expiry,
                            notifiable: $notifiable,
                            recipientName: $empName,
                            recipientPhone: $empPhone,
                            companyName: $empCompanyName,
                            companyId: $empCompanyId,
                            isCompany: false
                        ));
                    }
                }

                // C) Health Insurance
                if ($detail->insurance_expiry) {
                    $expiry = Carbon::parse($detail->insurance_expiry);
                    if ($expiry->lessThanOrEqualTo($horizonDate)) {
                        $alerts->push($this->formatAlert(
                            id: 'insurance_'.$detail->id,
                            category: 'documents',
                            type: 'insurance',
                            typeLabel: __('notifications.alerts.expiry_label', ['document' => __('notifications.documents.health_insurance')]),
                            title: $empName,
                            subtitle: __('notifications.alerts.insurance_subtitle'),
                            dueDate: $expiry,
                            notifiable: $notifiable,
                            recipientName: $empName,
                            recipientPhone: $empPhone,
                            companyName: $empCompanyName,
                            companyId: $empCompanyId,
                            isCompany: false
                        ));
                    }
                }

                // D) Work Permit
                if ($detail->work_permit_expiry) {
                    $expiry = Carbon::parse($detail->work_permit_expiry);
                    if ($expiry->lessThanOrEqualTo($horizonDate)) {
                        $alerts->push($this->formatAlert(
                            id: 'work_permit_'.$detail->id,
                            category: 'documents',
                            type: 'work_permit',
                            typeLabel: __('notifications.alerts.expiry_label', ['document' => __('notifications.documents.work_permit')]),
                            title: $empName,
                            subtitle: __('notifications.alerts.work_permit_subtitle', ['number' => $detail->work_permit_number ?? '—']),
                            dueDate: $expiry,
                            notifiable: $notifiable,
                            recipientName: $empName,
                            recipientPhone: $empPhone,
                            companyName: $empCompanyName,
                            companyId: $empCompanyId,
                            isCompany: false
                        ));
                    }
                }

                // E) Contract End Date
                if ($employee->contract_end_date) {
                    $expiry = Carbon::parse($employee->contract_end_date);
                    if ($expiry->lessThanOrEqualTo($horizonDate)) {
                        $alerts->push($this->formatAlert(
                            id: 'contract_'.$employee->id,
                            category: 'documents',
                            type: 'contract',
                            typeLabel: __('notifications.alerts.expiry_label', ['document' => __('notifications.documents.contract')]),
                            title: $empName,
                            subtitle: __('notifications.alerts.contract_subtitle'),
                            dueDate: $expiry,
                            notifiable: $notifiable,
                            recipientName: $empName,
                            recipientPhone: $empPhone,
                            companyName: $empCompanyName,
                            companyId: $empCompanyId,
                            isCompany: false
                        ));
                    }
                }
            }

            // 1.2 Company Licenses & Registrations Expiry
            $companies = Company::where(function ($q) {
                $q->whereNotNull('commercial_registration_expiry')
                    ->orWhereNotNull('municipality_license_expiry')
                    ->orWhereNotNull('civil_defense_license_expiry');
            })->get();

            foreach ($companies as $company) {
                $compName = $company->trade_name ?? $company->name ?? __('notifications.alerts.company_fallback');
                $ownerNotifiable = $company->owner?->user ?? $company;

                if ($company->commercial_registration_expiry) {
                    $expiry = Carbon::parse($company->commercial_registration_expiry);
                    if ($expiry->lessThanOrEqualTo($horizonDate)) {
                        $alerts->push($this->formatAlert(
                            id: 'cr_'.$company->id,
                            category: 'documents',
                            type: 'cr',
                            typeLabel: __('notifications.alerts.expiry_label', ['document' => __('notifications.documents.cr')]),
                            title: $compName,
                            subtitle: __('notifications.alerts.cr_subtitle', ['number' => $company->commercial_registration_number ?? '—']),
                            dueDate: $expiry,
                            notifiable: $ownerNotifiable,
                            recipientName: $compName,
                            recipientPhone: $company->phone,
                            companyName: $compName,
                            companyId: $company->id,
                            isCompany: true
                        ));
                    }
                }

                if ($company->municipality_license_expiry) {
                    $expiry = Carbon::parse($company->municipality_license_expiry);
                    if ($expiry->lessThanOrEqualTo($horizonDate)) {
                        $alerts->push($this->formatAlert(
                            id: 'municipality_'.$company->id,
                            category: 'documents',
                            type: 'municipality',
                            typeLabel: __('notifications.alerts.expiry_label', ['document' => __('notifications.documents.municipality')]),
                            title: $compName,
                            subtitle: __('notifications.alerts.municipality_subtitle', ['number' => $company->municipality_license_number ?? '—']),
                            dueDate: $expiry,
                            notifiable: $ownerNotifiable,
                            recipientName: $compName,
                            recipientPhone: $company->phone,
                            companyName: $compName,
                            companyId: $company->id,
                            isCompany: true
                        ));
                    }
                }

                if ($company->civil_defense_license_expiry) {
                    $expiry = Carbon::parse($company->civil_defense_license_expiry);
                    if ($expiry->lessThanOrEqualTo($horizonDate)) {
                        $alerts->push($this->formatAlert(
                            id: 'civil_defense_'.$company->id,
                            category: 'documents',
                            type: 'civil_defense',
                            typeLabel: __('notifications.alerts.expiry_label', ['document' => __('notifications.documents.civil_defense')]),
                            title: $compName,
                            subtitle: __('notifications.alerts.civil_defense_subtitle', ['number' => $company->civil_defense_license_number ?? '—']),
                            dueDate: $expiry,
                            notifiable: $ownerNotifiable,
                            recipientName: $compName,
                            recipientPhone: $company->phone,
                            companyName: $compName,
                            companyId: $company->id,
                            isCompany: true
                        ));
                    }
                }
            }

            // 1.3 Overdue Leaves Alert
            if (class_exists(Leave::class)) {
                $yesterday = $now->copy()->subDay()->format('Y-m-d');
                $overdueLeaves = Leave::with(['employee.user', 'employee.company'])
                    ->where('status', LeaveStatus::APPROVED)
                    ->whereNull('actual_return_date')
                    ->whereDate('end_date', '<=', $yesterday)
                    ->get();

                foreach ($overdueLeaves as $leave) {
                    $employee = $leave->employee;
                    if (! $employee) {
                        continue;
                    }
                    $empName = $employee->user?->name ?? __('notifications.alerts.employee_fallback', ['id' => $employee->id]);
                    $expectedReturnDate = Carbon::parse($leave->end_date)->addDay()->startOfDay();

                    $alerts->push($this->formatAlert(
                        id: 'leave_overdue_'.$leave->id,
                        category: 'documents',
                        type: 'leave_overdue',
                        typeLabel: __('notifications.alerts.leave_overdue_label'),
                        title: $empName,
                        subtitle: __('notifications.alerts.leave_overdue_subtitle', ['date' => $expectedReturnDate->format('Y-m-d')]),
                        dueDate: $expectedReturnDate,
                        notifiable: $employee->user ?? $employee,
                        recipientName: $empName,
                        recipientPhone: $employee->user?->phone,
                        companyName: $employee->company?->trade_name,
                        companyId: $employee->company_id,
                        isCompany: false
                    ));
                }
            }

            // Task due dates belong to assignment items, not the task catalog.
            $taskItems = TaskAssignmentItem::with(['task', 'taskAssignment.employee.user', 'taskAssignment.employee.company'])
                ->whereNotNull('due_date')
                ->whereDate('due_date', '<=', $horizonDate->toDateString())
                ->where('status', '!=', TaskStatus::COMPLETED->value)
                ->whereNull('completed_at')
                ->whereHas('taskAssignment', fn ($query) => $query->where('is_completed', false))
                ->get();

            foreach ($taskItems as $item) {
                $assignment = $item->taskAssignment;
                $employee = $assignment->employee;
                $assignee = $employee?->user;
                $recipientName = $assignee?->name ?? __('notifications.alerts.responsible_fallback');

                $alerts->push($this->formatAlert(
                    id: 'task_item_'.$item->id,
                    category: 'tasks',
                    type: 'task_assignment_item',
                    typeLabel: __('notifications.alerts.task_label'),
                    title: $item->task?->name ?? __('notifications.alerts.task_fallback_title', ['id' => $item->task_id]),
                    subtitle: $assignment->transaction_number.' | '.$recipientName,
                    dueDate: Carbon::parse($item->due_date),
                    notifiable: $assignment,
                    recipientName: $recipientName,
                    recipientPhone: $assignee?->phone,
                    companyName: $employee?->company?->trade_name,
                    companyId: $employee?->company_id,
                ));
            }
            // 3. Invoices Due / Overdue
            if (class_exists(Invoice::class) && Schema::hasColumn((new Invoice)->getTable(), 'due_date')) {
                $invoices = Invoice::with('customer')->whereNotNull('due_date')->where('payment_status', '!=', 'paid')->get();
                foreach ($invoices as $invoice) {
                    $dueDate = Carbon::parse($invoice->due_date);
                    if ($dueDate->lessThanOrEqualTo($horizonDate)) {
                        $alerts->push($this->formatAlert(
                            id: 'invoice_'.$invoice->id,
                            category: 'invoices',
                            type: 'invoice',
                            typeLabel: __('notifications.alerts.invoice_label'),
                            title: __('notifications.alerts.invoice_title', ['number' => $invoice->invoice_number ?? '#'.$invoice->id]),
                            subtitle: __('notifications.alerts.invoice_subtitle', [
                                'customer' => $invoice->customer?->name ?? '—',
                                'amount' => number_format($invoice->total_amount ?? 0, 2),
                                'currency' => __('notifications.alerts.currency'),
                            ]),
                            dueDate: $dueDate,
                            notifiable: $invoice->customer?->user ?? $invoice->customer,
                            recipientName: $invoice->customer?->name ?? __('notifications.alerts.customer_fallback'),
                            recipientPhone: $invoice->customer?->phone ?? null
                        ));
                    }
                }
            }

            // 4. Violations Alerts (Legal Deadline, Admin Execution, Suspended/Payment Due, Deadlines)
            if (class_exists(Violation::class)) {
                $unpaidViolations = Violation::with(['company', 'category', 'type'])
                    ->where('payment_status', '!=', ViolationPaymentStatus::PAID->value)
                    ->get();

                foreach ($unpaidViolations as $violation) {
                    $company = $violation->company;
                    $compName = $company?->trade_name ?? __('notifications.alerts.company_fallback');
                    $ownerNotifiable = $company?->owner?->user ?? $company;
                    $vNumber = $violation->violation_number ?? ($violation->external_violation_number ? "#{$violation->external_violation_number}" : "#{$violation->id}");
                    $remainingFormatted = number_format($violation->remaining_amount, 2).' '.__('violations.transactions.stats.unit');

                    // 4.1 Legal Deadline Alert (Exceeded 60 days from violation date or legal_deadline passed)
                    $daysSinceViolation = $violation->violation_date ? Carbon::parse($violation->violation_date)->diffInDays($now, false) : 0;
                    $isLegalExceeded = $daysSinceViolation > 60 || ($violation->legal_deadline && Carbon::parse($violation->legal_deadline)->isPast());

                    if ($isLegalExceeded || $violation->stage === ViolationStage::LEGAL) {
                        $dueDate = $violation->legal_deadline ? Carbon::parse($violation->legal_deadline) : Carbon::parse($violation->violation_date)->addDays(60);
                        $alerts->push($this->formatAlert(
                            id: 'violation_legal_'.$violation->id,
                            category: 'violations',
                            type: 'legal_deadline',
                            typeLabel: __('violations.stages.legal'),
                            title: __('violations.notifications.legal_deadline_warning_title')." — {$vNumber}",
                            subtitle: "{$compName} | {$violation->issuing_authority} | ".__('violations.violations.fields.remaining_amount').": {$remainingFormatted}",
                            dueDate: $dueDate,
                            notifiable: $ownerNotifiable,
                            recipientName: $compName,
                            recipientPhone: $company?->phone,
                            companyName: $compName,
                            companyId: $violation->company_id,
                            isCompany: true
                        ));
                    }

                    // 4.2 Administrative Execution Stage Alert
                    if ($violation->stage === ViolationStage::ADMIN_EXECUTION || ($violation->admin_execution_date && Carbon::parse($violation->admin_execution_date)->lessThanOrEqualTo($horizonDate))) {
                        $dueDate = $violation->admin_execution_date ? Carbon::parse($violation->admin_execution_date) : $now;
                        $alerts->push($this->formatAlert(
                            id: 'violation_admin_exec_'.$violation->id,
                            category: 'violations',
                            type: 'admin_execution',
                            typeLabel: __('violations.stages.admin_execution'),
                            title: __('violations.notifications.admin_execution_title')." — {$vNumber}",
                            subtitle: "{$compName} | {$violation->issuing_authority} | ".__('violations.violations.fields.remaining_amount').": {$remainingFormatted}",
                            dueDate: $dueDate,
                            notifiable: $ownerNotifiable,
                            recipientName: $compName,
                            recipientPhone: $company?->phone,
                            companyName: $compName,
                            companyId: $violation->company_id,
                            isCompany: true
                        ));
                    }

                    // 4.3 Suspended / Payment Due Stage Alert
                    if ($violation->stage === ViolationStage::SUSPENDED) {
                        $dueDate = $violation->closure_date ? Carbon::parse($violation->closure_date) : $now;
                        $alerts->push($this->formatAlert(
                            id: 'violation_suspended_'.$violation->id,
                            category: 'violations',
                            type: 'suspended',
                            typeLabel: __('violations.stages.suspended'),
                            title: __('violations.notifications.suspended_title')." — {$vNumber}",
                            subtitle: "{$compName} | {$violation->issuing_authority} | ".__('violations.violations.fields.remaining_amount').": {$remainingFormatted}",
                            dueDate: $dueDate,
                            notifiable: $ownerNotifiable,
                            recipientName: $compName,
                            recipientPhone: $company?->phone,
                            companyName: $compName,
                            companyId: $violation->company_id,
                            isCompany: true
                        ));
                    }

                    // 4.4 Approaching Correction / Objection / Grace Stage Deadline
                    $stageDeadline = match ($violation->stage) {
                        ViolationStage::CORRECTION => $violation->correction_deadline ? Carbon::parse($violation->correction_deadline) : null,
                        ViolationStage::OBJECTION => $violation->objection_deadline ? Carbon::parse($violation->objection_deadline) : null,
                        ViolationStage::GRACE => $violation->grace_deadline ? Carbon::parse($violation->grace_deadline) : null,
                        default => null,
                    };

                    if ($stageDeadline && $stageDeadline->lessThanOrEqualTo($horizonDate)) {
                        $alerts->push($this->formatAlert(
                            id: 'violation_stage_'.$violation->id,
                            category: 'violations',
                            type: 'stage_deadline',
                            typeLabel: $violation->stage->getLabel(),
                            title: __('violations.notifications.stage_expiring_title')." — {$vNumber}",
                            subtitle: "{$compName} | {$violation->issuing_authority} | ".__('violations.violations.fields.remaining_amount').": {$remainingFormatted}",
                            dueDate: $stageDeadline,
                            notifiable: $ownerNotifiable,
                            recipientName: $compName,
                            recipientPhone: $company?->phone,
                            companyName: $compName,
                            companyId: $violation->company_id,
                            isCompany: true
                        ));
                    }
                }
            }

            // 5. Active Service Transactions Alerts
            if (class_exists(ServiceTransaction::class)) {
                $activeTransactions = ServiceTransaction::with(['company', 'employee.user', 'service'])
                    ->where('service_status', 'active')
                    ->whereNotNull('due_date')
                    ->get();

                foreach ($activeTransactions as $tx) {
                    $dueDate = Carbon::parse($tx->due_date);
                    if ($dueDate->lessThanOrEqualTo($horizonDate)) {
                        $title = $tx->display_service_name." — {$tx->transaction_number}";
                        $subtitle = "{$tx->display_beneficiary} | ".__('services_tracking.fields.remaining_amount').': '.number_format($tx->remaining_amount, 2).' SAR';
                        $alerts->push($this->formatAlert(
                            id: 'service_'.$tx->id,
                            category: 'tasks',
                            type: 'service_due',
                            typeLabel: __('services_tracking.single'),
                            title: $title,
                            subtitle: $subtitle,
                            dueDate: $dueDate,
                            notifiable: $tx->executor?->user ?? $tx->company?->owner?->user ?? null,
                            recipientName: $tx->display_beneficiary,
                            recipientPhone: $tx->beneficiary_phone ?? $tx->employee?->user?->phone,
                            companyName: $tx->company?->trade_name,
                            companyId: $tx->company_id,
                            isCompany: ($tx->scope_type === 'internal' && $tx->service_target === 'company')
                        ));
                    }
                }
            }

            // 6. Active Unpaid / Overdue Debts
            if (class_exists(Debt::class)) {
                $debts = Debt::with(['notifyEmployee.user', 'employee.user', 'company'])
                    ->where('status', '!=', 'paid')
                    ->whereNotNull('due_date')
                    ->get();

                foreach ($debts as $debt) {
                    $dueDate = Carbon::parse($debt->due_date);
                    if ($dueDate->lessThanOrEqualTo($horizonDate)) {
                        $debtorName = $debt->beneficiary_name ?? '—';
                        $remaining = number_format((float) ($debt->remaining_amount ?? 0), 2).' '.__('notifications.alerts.currency');
                        $notifiable = $debt->notifyEmployee?->user ?? $debt->executor?->user ?? $debt->company?->owner?->user;
                        $debtNumber = $debt->debt_number ?? ('#'.$debt->id);

                        $subtitle = __('notifications.alerts.debt_subtitle', ['debtor' => $debtorName, 'remaining' => $remaining]);
                        if (! empty($debt->notification_notes)) {
                            $subtitle .= ' | '.$debt->notification_notes;
                        }

                        $alerts->push($this->formatAlert(
                            id: 'debt_'.$debt->id,
                            category: 'invoices',
                            type: 'debt_due',
                            typeLabel: __('debts.single'),
                            title: __('debts.notifications.due_alert_title', ['number' => $debtNumber]),
                            subtitle: $subtitle,
                            dueDate: $dueDate,
                            notifiable: $notifiable,
                            recipientName: $debt->notifyEmployee?->name ?? $debtorName,
                            recipientPhone: $debt->notifyEmployee?->phone ?? $debt->beneficiary_phone,
                            companyName: $debt->company?->trade_name,
                            companyId: $debt->company_id,
                            isCompany: false
                        ));
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::error('[NotificationAlertsService] Error resolving active alerts: '.$e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);
        }

        // Apply filters
        if ($category && $category !== 'all') {
            if ($category === 'tasks_invoices') {
                $alerts = $alerts->whereIn('category', ['tasks', 'invoices']);
            } else {
                $alerts = $alerts->where('category', $category);
            }
        }

        // Filter by targetType (employees vs companies)
        if ($targetType && $targetType !== 'all') {
            if ($targetType === 'employees') {
                $alerts = $alerts->where('is_company', false);
            } elseif ($targetType === 'companies') {
                $alerts = $alerts->where('is_company', true);
            }
        }

        // Apply document type / reason filter (supports single or multi-select array)
        $docTypes = FilterBarService::values($documentType, ['all']);
        if (! empty($docTypes)) {
            $alerts = $alerts->whereIn('type', $docTypes);
        }

        // Filter by company ID (supports single or multi-select array)
        $compIds = FilterBarService::values($companyId);
        if (! empty($compIds)) {
            $alerts = $alerts->filter(fn ($a) => in_array($a['company_id'], $compIds, false));
        }

        // Enforce user company authorization scope for non-superadmins
        $currentUser = auth()->user();
        if ($currentUser && ! $currentUser->isSuperAdmin()) {
            $authorizedIds = array_map('intval', CompanyFormService::getAuthorizedCompanyIds($currentUser));
            $alerts = $alerts->filter(function ($a) use ($authorizedIds) {
                if ($a['company_id'] === null) {
                    return true;
                }

                return in_array((int) $a['company_id'], $authorizedIds, true);
            });
        }

        // Filter by Date Range
        if ($dateFrom) {
            $alerts = $alerts->where('due_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $alerts = $alerts->where('due_date', '<=', $dateTo);
        }

        // Filter by Urgency / Status (supports single or multi-select array)
        $statuses = FilterBarService::values($urgency, ['all']);
        if (! empty($statuses)) {
            $alerts = $alerts->filter(function ($alert) use ($statuses) {
                $days = $alert['days_remaining'];
                foreach ($statuses as $st) {
                    $matches = match ($st) {
                        'overdue' => $days < 0,
                        'urgent' => $days >= 0 && $days <= 15,
                        'warning' => $days > 15 && $days <= 90,
                        'safe' => $days > 90,
                        default => true,
                    };
                    if ($matches) {
                        return true;
                    }
                }

                return false;
            });
        }

        if ($search) {
            $searchLower = mb_strtolower(trim($search));
            $alerts = $alerts->filter(function ($alert) use ($searchLower) {
                return str_contains(mb_strtolower($alert['title'] ?? ''), $searchLower)
                    || str_contains(mb_strtolower($alert['type_label'] ?? ''), $searchLower)
                    || str_contains(mb_strtolower($alert['subtitle'] ?? ''), $searchLower)
                    || str_contains(mb_strtolower($alert['company_name'] ?? ''), $searchLower)
                    || str_contains(mb_strtolower($alert['recipient_name'] ?? ''), $searchLower);
            });
        }

        // Sort by urgency: overdue and closest first
        return $alerts->sortBy('days_remaining')->values();
    }

    /**
     * Get summary counts for header widgets and badges.
     */
    public function getSummaryCounts(): array
    {
        $all = $this->getActiveAlerts('all');
        $urgent = $all->where('is_urgent', true)->count();
        $overdue = $all->where('days_remaining', '<', 0)->count();
        $documents = $all->where('category', 'documents')->count();
        $tasks = $all->where('category', 'tasks')->count();
        $invoices = $all->where('category', 'invoices')->count();
        $violations = $all->where('category', 'violations')->count();

        // Per-type counts for the document type filter badges
        $typeCounts = [];
        $docAlerts = $all->where('category', 'documents');
        foreach (['iqama', 'work_permit', 'insurance', 'contract', 'passport', 'cr', 'municipality', 'civil_defense'] as $t) {
            $typeCounts[$t] = $docAlerts->where('type', $t)->count();
        }

        return [
            'total' => $all->count(),
            'urgent' => $urgent,
            'overdue' => $overdue,
            'documents' => $documents,
            'tasks' => $tasks,
            'invoices' => $invoices,
            'violations' => $violations,
            'types' => $typeCounts,
        ];
    }

    /**
     * Helper to format a single alert structure.
     */
    protected function formatAlert(
        string $id,
        string $category,
        string $type,
        string $typeLabel,
        string $title,
        string $subtitle,
        Carbon $dueDate,
        mixed $notifiable,
        string $recipientName,
        ?string $recipientPhone = null,
        ?string $companyName = null,
        ?int $companyId = null,
        bool $isCompany = false
    ): array {
        $daysRemaining = (int) Carbon::today()->diffInDays($dueDate, false);
        $isUrgent = $daysRemaining <= 15;

        $urgencyLevel = match (true) {
            $daysRemaining < 0 => 'overdue',
            $daysRemaining <= 7 => 'critical',
            $daysRemaining <= 30 => 'warning',
            default => 'normal',
        };

        $badgeColor = match ($urgencyLevel) {
            'overdue', 'critical' => 'danger',
            'warning' => 'warning',
            default => 'info',
        };

        $statusText = match (true) {
            $daysRemaining < 0 => __('notifications.stages.days_overdue', ['days' => abs($daysRemaining)]),
            $daysRemaining == 0 => __('notifications.stages.expires_today'),
            default => __('notifications.stages.days_remaining', ['days' => $daysRemaining]),
        };

        return [
            'id' => $id,
            'category' => $category,
            'type' => $type,
            'type_label' => $typeLabel,
            'title' => $title,
            'subtitle' => $subtitle,
            'due_date' => $dueDate->format('Y-m-d'),
            'days_remaining' => $daysRemaining,
            'is_urgent' => $isUrgent,
            'urgency_level' => $urgencyLevel,
            'badge_color' => $badgeColor,
            'status_text' => $statusText,
            'notifiable' => $notifiable,
            'recipient_name' => $recipientName,
            'recipient_phone' => $recipientPhone,
            'company_name' => $companyName,
            'company_id' => $companyId,
            'is_company' => $isCompany,
        ];
    }
}
