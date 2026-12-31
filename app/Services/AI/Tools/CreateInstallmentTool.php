<?php

namespace App\Services\AI\Tools;

use App\Enums\InstallmentStatus;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Installment;
use App\Models\InstallmentType;
use App\Models\User;
use App\Services\AI\Contracts\GeminiToolInterface;
use App\Services\AI\EmployeeNameMatcher;
use App\Services\AI\SmartImportFailure;
use App\Services\CompanyFormService;
use App\Services\Departments\DepartmentManagerResolverService;
use App\Services\Installments\InstallmentApprovalService;
use Carbon\Carbon;
use Illuminate\Support\Str;

class CreateInstallmentTool implements GeminiToolInterface
{
    public function getName(): string
    {
        return 'create_installment_record';
    }

    public function getDeclaration(): array
    {
        return [
            'name' => $this->getName(),
            'description' => 'إضافة قسط مالي أو التزام قائم سابق على الموظف ضمن صلاحيات ونطاق المستخدم، أو إرسال طلب اعتماد صرف سلفة جديدة عند تحديد خيار الصرف الجديد. تنبيه: لا تستخدم هذه الأداة لتسجيل سداد/دفعة مسددة — استخدم create_installment_payment حصراً.',
            'parameters' => [
                'type' => 'OBJECT',
                'properties' => [
                    'employee_identifier' => [
                        'type' => 'STRING',
                        'description' => 'اسم الموظف كما هو في الكشف أو رقم الهوية/الإقامة',
                    ],
                    'employee_name_ar' => [
                        'type' => 'STRING',
                        'description' => 'اسم الموظف باللغة العربية إن وجد',
                    ],
                    'employee_name_en' => [
                        'type' => 'STRING',
                        'description' => 'اسم الموظف باللغة الإنجليزية إن وجد',
                    ],
                    'total_amount' => [
                        'type' => 'NUMBER',
                        'description' => 'إجمالي مبلغ القسط أو السلفة بالريال السعودي',
                    ],
                    'company_name' => [
                        'type' => 'STRING',
                        'description' => 'اسم المؤسسة أو الشركة التابع لها العامل إن وجدت (اختياري)',
                    ],
                    'operator_name' => [
                        'type' => 'STRING',
                        'description' => 'اسم منفذ أو مسجل العملية إن وجد (اختياري)',
                    ],
                    'months_count' => [
                        'type' => 'INTEGER',
                        'description' => 'مدة التقسيط بالأشهر (الافتراضي 1)',
                    ],
                    'down_payment' => [
                        'type' => 'NUMBER',
                        'description' => 'الدفعة المقدمة الافتتاحية للالتزام السابق فقط (الافتراضي 0)',
                    ],
                    'installment_type' => [
                        'type' => 'STRING',
                        'description' => 'نوع القسط أو السلفة (مثال: كفالات شهرية، تجديد إقامة، سلفة شخصية)',
                    ],
                    'installment_date' => [
                        'type' => 'STRING',
                        'description' => 'تاريخ القسط بصيغة YYYY-MM-DD',
                    ],
                    'description' => [
                        'type' => 'STRING',
                        'description' => 'البيان أو الملاحظات الواردة في الكشف',
                    ],
                    'company_id' => [
                        'type' => 'INTEGER',
                        'description' => 'معرف المؤسسة المحددة من شاشة الاستيراد (لا تمرره من الملف)',
                    ],
                    'entry_mode' => [
                        'type' => 'STRING',
                        'description' => 'prior_obligation للالتزام السابق (الافتراضي) أو new_advance_disbursement لإرسال طلب صرف سلفة جديدة للاعتماد',
                    ],
                    'payment_method' => [
                        'type' => 'STRING',
                        'description' => 'طريقة الصرف عند طلب سلفة جديدة: cash أو bank',
                    ],
                    'reference_number' => [
                        'type' => 'STRING',
                        'description' => 'مرجع التحويل عند الصرف البنكي',
                    ],
                    'destination_reference' => [
                        'type' => 'STRING',
                        'description' => 'وجهة التحويل عند الصرف البنكي',
                    ],
                    'proof_path' => [
                        'type' => 'STRING',
                        'description' => 'مسار إثبات التحويل عند الصرف البنكي',
                    ],
                ],
                'required' => ['employee_identifier', 'total_amount'],
            ],
        ];
    }

    public function execute(array $arguments): array
    {
        try {
            $user = auth()->user();
            if (! $user instanceof User || ! DepartmentManagerResolverService::isActiveStatus($user->status)) {
                return ['success' => false, 'message' => __('financial.errors.unauthenticated')];
            }

            if (! $user->can('create', Installment::class)) {
                return ['success' => false, 'message' => __('finance.installments.approval.errors.unauthorized_submit')];
            }

            $identifier = trim((string) ($arguments['employee_identifier'] ?? $arguments['name'] ?? ''));
            $explicitNameAr = trim((string) ($arguments['employee_name_ar'] ?? $arguments['name_ar'] ?? ''));
            $explicitNameEn = trim((string) ($arguments['employee_name_en'] ?? $arguments['name_en'] ?? ''));

            if ($explicitNameAr !== '' && ! str_contains($identifier, $explicitNameAr)) {
                $identifier = trim($identifier.' '.$explicitNameAr);
            }
            if ($explicitNameEn !== '' && ! str_contains(strtolower($identifier), strtolower($explicitNameEn))) {
                $identifier = trim($identifier.' '.$explicitNameEn);
            }

            $totalAmount = round((float) ($arguments['total_amount'] ?? 0), 2);
            $monthsCount = max(1, (int) ($arguments['months_count'] ?? 1));
            $downPayment = round((float) ($arguments['down_payment'] ?? 0), 2);
            $rawDate = trim((string) ($arguments['installment_date'] ?? $arguments['date'] ?? $arguments['transaction_date'] ?? ''));
            $date = $rawDate !== '' ? Carbon::parse($rawDate)->format('Y-m-d') : now()->toDateString();

            $companyName = trim((string) ($arguments['company_name'] ?? ''));
            $operatorName = trim((string) ($arguments['operator_name'] ?? $arguments['executed_by'] ?? ''));
            $typeName = trim((string) ($arguments['installment_type'] ?? 'كفالات'));
            $desc = trim((string) ($arguments['description'] ?? ''));
            $entryMode = trim((string) ($arguments['entry_mode'] ?? 'prior_obligation'));

            if ($identifier === '' && $explicitNameAr === '' && $explicitNameEn === '') {
                return ['success' => false, 'message' => __('finance.installments.approval.errors.employee_required')];
            }

            if ($totalAmount <= 0) {
                return ['success' => false, 'message' => __('financial.errors.invalid_amount')];
            }

            // Safety guard: reject payment lines routed to debt creation.
            if (preg_match('/^(وذلك عن\s+)?(تسديد|سداد)(\s+أقساط|\s+قسط|\s+سلفة)?$/u', $desc)) {
                return [
                    'success' => false,
                    'message' => __('finance.installments.approval.errors.payment_line_use_repayment_tool'),
                ];
            }

            // 1. Resolve company strictly within user's authorized scope before any write.
            $explicitCompanyId = ! empty($arguments['company_id']) ? (int) $arguments['company_id'] : null;
            $companyId = $this->resolveAuthorizedCompanyId($user, $companyName, $explicitCompanyId);
            if ($companyId === null) {
                return ['success' => false, 'message' => __('financial.errors.out_of_company_scope')];
            }

            // 2. Resolve employee within scope; create missing employee only if explicitly authorized.
            $employee = $this->resolveAuthorizedEmployee(
                user: $user,
                identifier: $identifier,
                companyId: $companyId,
                explicitNameAr: $explicitNameAr !== '' ? $explicitNameAr : null,
                explicitNameEn: $explicitNameEn !== '' ? $explicitNameEn : null,
            );
            if (! $employee) {
                return ['success' => false, 'message' => __('finance.installments.approval.errors.employee_out_of_scope_or_unauthorized')];
            }

            // 3. Resolve installment type within scope; create missing type only if authorized.
            $type = $this->resolveAuthorizedInstallmentType($user, $companyId, $typeName !== '' ? $typeName : 'كفالات');
            if (! $type) {
                return ['success' => false, 'message' => __('finance.installments.approval.errors.installment_type_unauthorized')];
            }

            // 4. Route new advance disbursements through the unified approval workflow.
            if ($entryMode === 'new_advance_disbursement') {
                $request = InstallmentApprovalService::submitAdvanceDisbursement(
                    input: [
                        'beneficiary_type' => 'internal',
                        'company_id' => $companyId,
                        'employee_id' => $employee->id,
                        'installment_type_id' => $type->id,
                        'installment_date' => $date,
                        'total_amount' => $totalAmount,
                        'down_payment' => $downPayment,
                        'months_count' => $monthsCount,
                        'payment_method' => $arguments['payment_method'] ?? 'cash',
                        'reference_number' => $arguments['reference_number'] ?? null,
                        'destination_reference' => $arguments['destination_reference'] ?? null,
                        'proof_path' => $arguments['proof_path'] ?? null,
                        'description' => $desc !== '' ? $desc : null,
                    ],
                    submitter: $user,
                    notes: $desc !== '' ? $desc : null,
                    attemptKey: 'ai-adv:'.Str::uuid()->toString(),
                );

                return [
                    'success' => true,
                    'message' => __('finance.installments.approval.notifications.submitted_toast', [
                        'number' => $request->request_number,
                    ]),
                    'details' => [
                        'request_number' => $request->request_number,
                        'status' => $request->status?->value,
                        'amount' => number_format($totalAmount, 2),
                    ],
                ];
            }

            // 5. Prior obligation direct registration (no disbursement, paid_amount forced to 0).
            $duplicate = $this->findDuplicate($employee, $totalAmount, $date, $desc);
            if ($duplicate) {
                return [
                    'success' => false,
                    'message' => __('finance.installments.approval.errors.duplicate_prior_obligation', [
                        'number' => $duplicate->installment_number,
                    ]),
                ];
            }

            $executedById = $operatorName !== '' ? EmployeeNameMatcher::find($operatorName)?->id : null;

            $installment = Installment::create([
                'transaction_type' => 'installment',
                'beneficiary_type' => 'internal',
                'company_id' => $companyId,
                'employee_id' => $employee->id,
                'installment_type_id' => $type->id,
                'installment_date' => $date,
                'total_amount' => $totalAmount,
                'down_payment' => max(0, $downPayment),
                'paid_amount' => 0,
                'months_count' => $monthsCount,
                'status' => InstallmentStatus::OPEN,
                'executed_by' => $executedById ?: $user->employee?->id,
                'description' => $desc !== '' ? $desc : ($employee->user?->name ?? 'Installment'),
                'metadata' => [
                    'origin' => 'prior_obligation',
                    'prior_registration' => [
                        'source' => 'ai_tool',
                        'recorded_by_user_id' => $user->id,
                        'recorded_at' => now()->toDateTimeString(),
                    ],
                ],
            ]);

            return [
                'success' => true,
                'message' => __('finance.installments.approval.notifications.prior_obligation_recorded', [
                    'number' => $installment->installment_number,
                ]),
                'record_name' => $employee->user?->name ?? '#'.$installment->id,
                'details' => [
                    'amount' => number_format($totalAmount, 2),
                    'monthly_amount' => number_format((float) $installment->monthly_amount, 2),
                    'months_count' => $monthsCount,
                    'installment_number' => $installment->installment_number,
                ],
            ];
        } catch (\Throwable $e) {
            return SmartImportFailure::forTool($this->getName(), $e);
        }
    }

    protected function resolveAuthorizedCompanyId(User $user, string $companyName, ?int $explicitCompanyId): ?int
    {
        $authorizedIds = $user->isSuperAdmin()
            ? null
            : array_map('intval', CompanyFormService::getAuthorizedCompanyIds($user));

        if ($companyName !== '') {
            $existing = Company::query()->where('trade_name', $companyName)->first();
            if ($existing) {
                $id = (int) $existing->id;
                if ($authorizedIds !== null && ! in_array($id, $authorizedIds, true)) {
                    return null;
                }

                return $id;
            }

            // Never create a replacement for an out-of-scope company or without explicit create permission.
            if (! $user->can('create', Company::class)) {
                return null;
            }

            $res = CompanyFormService::resolveOrCreateCompanyByName($companyName, $explicitCompanyId);
            $createdId = ! empty($res['company_id']) ? (int) $res['company_id'] : null;
            if (! $createdId) {
                return null;
            }

            if ($authorizedIds !== null) {
                $freshAuthorized = array_map('intval', CompanyFormService::getAuthorizedCompanyIds($user));
                if (! in_array($createdId, $freshAuthorized, true)) {
                    return null;
                }
            }

            return $createdId;
        }

        if ($explicitCompanyId !== null && $explicitCompanyId > 0) {
            if ($authorizedIds !== null && ! in_array($explicitCompanyId, $authorizedIds, true)) {
                return null;
            }

            return $explicitCompanyId;
        }

        return null;
    }

    protected function resolveAuthorizedEmployee(
        User $user,
        string $identifier,
        int $companyId,
        ?string $explicitNameAr,
        ?string $explicitNameEn,
    ): ?Employee {
        $found = EmployeeNameMatcher::resolveEmployee($identifier, $companyId);

        if ($found) {
            if ((int) $found->company_id !== $companyId) {
                return null;
            }

            if ($user->branch_id && ! $user->canAccessAllBranches() && $found->branch_id && (int) $found->branch_id !== (int) $user->branch_id) {
                return null;
            }

            return $found;
        }

        if (! $user->can('create', Employee::class)) {
            return null;
        }

        $created = EmployeeNameMatcher::findOrCreate($identifier, $companyId, null, $explicitNameAr, $explicitNameEn);
        if ((int) $created->company_id !== $companyId) {
            return null;
        }

        return $created;
    }

    protected function resolveAuthorizedInstallmentType(User $user, int $companyId, string $typeName): ?InstallmentType
    {
        $existing = InstallmentType::query()
            ->where('name', $typeName)
            ->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'))
            ->first();

        if ($existing) {
            return $existing;
        }

        if (! $user->can('create', InstallmentType::class)) {
            return null;
        }

        return InstallmentType::create([
            'company_id' => $companyId,
            'name' => $typeName,
            'category' => 'advances',
            'status' => 'active',
        ]);
    }

    protected function findDuplicate(Employee $employee, float $totalAmount, string $date, string $desc): ?Installment
    {
        $candidatesOnSameDate = Installment::query()
            ->where('employee_id', $employee->id)
            ->whereDate('installment_date', $date)
            ->get();

        foreach ($candidatesOnSameDate as $cand) {
            if (abs((float) $cand->total_amount - $totalAmount) > 0.01) {
                continue;
            }

            if (trim((string) $cand->description) === $desc || $desc === '' || trim((string) $cand->description) === '') {
                return $cand;
            }
        }

        return null;
    }
}
