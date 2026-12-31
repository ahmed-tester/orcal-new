<?php

namespace App\Services\AI\Tools;

use App\Enums\InstallmentPaymentSource;
use App\Models\Employee;
use App\Models\Installment;
use App\Models\InstallmentPayment;
use App\Models\User;
use App\Services\AI\Contracts\GeminiToolInterface;
use App\Services\AI\EmployeeNameMatcher;
use App\Services\AI\SmartImportFailure;
use App\Services\CompanyFormService;
use App\Services\Departments\DepartmentManagerResolverService;
use App\Services\Installments\InstallmentApprovalService;
use Carbon\Carbon;
use Illuminate\Support\Str;

class CreateInstallmentPaymentTool implements GeminiToolInterface
{
    public function getName(): string
    {
        return 'create_installment_payment';
    }

    public function getDeclaration(): array
    {
        return [
            'name' => $this->getName(),
            'description' => 'إرسال طلب اعتماد سداد لقسط أو سلفة قائمة عبر دورة مراجعة الخزنة واعتماد المدير. لا ينفذ السداد مباشرة ولا يقبل الزيادة عن المتبقي ولا يقبل خصم الراتب.',
            'parameters' => [
                'type' => 'OBJECT',
                'properties' => [
                    'employee_identifier' => [
                        'type' => 'STRING',
                        'description' => 'اسم الموظف أو رقمه الوظيفي أو رقم الهوية/الإقامة',
                    ],
                    'employee_name_ar' => [
                        'type' => 'STRING',
                        'description' => 'اسم الموظف باللغة العربية إن وجد',
                    ],
                    'employee_name_en' => [
                        'type' => 'STRING',
                        'description' => 'اسم الموظف باللغة الإنجليزية إن وجد',
                    ],
                    'amount' => [
                        'type' => 'NUMBER',
                        'description' => 'المبلغ المسدد بالريال السعودي',
                    ],
                    'payment_date' => [
                        'type' => 'STRING',
                        'description' => 'تاريخ السداد بصيغة YYYY-MM-DD',
                    ],
                    'installment_date' => [
                        'type' => 'STRING',
                        'description' => 'تاريخ القسط المراد السداد عنه بصيغة YYYY-MM-DD',
                    ],
                    'installment_number' => [
                        'type' => 'STRING',
                        'description' => 'رقم القسط في النظام إن وجد',
                    ],
                    'installment_schedule_id' => [
                        'type' => 'INTEGER',
                        'description' => 'معرف الجدولة الشهرية إن كان العقد مجدولاً',
                    ],
                    'payment_source' => [
                        'type' => 'STRING',
                        'description' => 'طريقة السداد: cash أو bank (خصم الراتب غير مسموح)',
                    ],
                    'payer_name' => [
                        'type' => 'STRING',
                        'description' => 'اسم الدافع للقبض النقدي',
                    ],
                    'reference_number' => [
                        'type' => 'STRING',
                        'description' => 'مرجع التحويل البنكي عند السداد البنكي',
                    ],
                    'destination_type' => [
                        'type' => 'STRING',
                        'description' => 'نوع وجهة التحويل البنكي (مثل company_bank)',
                    ],
                    'destination_reference' => [
                        'type' => 'STRING',
                        'description' => 'مرجع وجهة التحويل البنكي',
                    ],
                    'proof_path' => [
                        'type' => 'STRING',
                        'description' => 'مسار إثبات التحويل البنكي',
                    ],
                    'description' => [
                        'type' => 'STRING',
                        'description' => 'البيان أو تفاصيل السداد',
                    ],
                    'company_id' => [
                        'type' => 'INTEGER',
                        'description' => 'معرف المؤسسة المحددة من شاشة الاستيراد',
                    ],
                ],
                'required' => ['employee_identifier', 'amount'],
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

            if (! $user->can('create', InstallmentPayment::class)) {
                return ['success' => false, 'message' => __('finance.installments.approval.errors.unauthorized_submit')];
            }

            $rawSource = strtolower(trim((string) ($arguments['payment_source'] ?? InstallmentPaymentSource::CASH->value)));
            if ($rawSource === InstallmentPaymentSource::PAYROLL_DEDUCTION->value || ! empty($arguments['payroll_record_id'])) {
                return ['success' => false, 'message' => __('finance.installments.approval.errors.payroll_deduction_disabled')];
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

            $amount = round((float) ($arguments['amount'] ?? 0), 2);
            $rawDate = trim((string) ($arguments['payment_date'] ?? $arguments['date'] ?? $arguments['transaction_date'] ?? ''));
            $date = $rawDate !== '' ? Carbon::parse($rawDate)->format('Y-m-d') : now()->toDateString();
            $rawInstallmentDate = trim((string) ($arguments['installment_date'] ?? ''));
            $installmentDate = $rawInstallmentDate !== '' ? Carbon::parse($rawInstallmentDate)->format('Y-m-d') : '';
            $installmentNumber = trim((string) ($arguments['installment_number'] ?? ''));
            $desc = trim((string) ($arguments['description'] ?? ''));

            if ($identifier === '') {
                return ['success' => false, 'message' => __('finance.installments.approval.errors.employee_required')];
            }

            if ($amount <= 0) {
                return ['success' => false, 'message' => __('financial.errors.invalid_amount')];
            }

            $explicitCompanyId = ! empty($arguments['company_id']) ? (int) $arguments['company_id'] : null;
            $authorizedCompanyIds = $user->isSuperAdmin()
                ? null
                : array_map('intval', CompanyFormService::getAuthorizedCompanyIds($user));

            if ($authorizedCompanyIds !== null && $authorizedCompanyIds === []) {
                return ['success' => false, 'message' => __('financial.errors.out_of_company_scope')];
            }

            if ($explicitCompanyId !== null && $authorizedCompanyIds !== null && ! in_array($explicitCompanyId, $authorizedCompanyIds, true)) {
                return ['success' => false, 'message' => __('financial.errors.out_of_company_scope')];
            }

            $employee = EmployeeNameMatcher::resolveEmployee($identifier, $explicitCompanyId, $authorizedCompanyIds);
            if (! $employee) {
                return ['success' => false, 'message' => __('finance.installments.approval.errors.employee_out_of_scope_or_unauthorized')];
            }

            if ($authorizedCompanyIds !== null && ! in_array((int) $employee->company_id, $authorizedCompanyIds, true)) {
                return ['success' => false, 'message' => __('financial.errors.out_of_company_scope')];
            }

            $target = $this->resolveTargetInstallment($employee, $installmentNumber, $installmentDate);
            if (! $target) {
                return [
                    'success' => false,
                    'message' => __('smart_import.service.installment_not_found', [
                        'name' => $employee->user?->name ?? $identifier,
                        'date' => $installmentDate !== '' ? $installmentDate : $date,
                    ]),
                ];
            }

            $scheduleId = ! empty($arguments['installment_schedule_id']) ? (int) $arguments['installment_schedule_id'] : null;
            if ($scheduleId === null && $target->schedules()->exists()) {
                $scheduleId = $target->schedules()
                    ->where('remaining_amount', '>', 0)
                    ->orderBy('installment_order')
                    ->value('id');
            }

            $request = InstallmentApprovalService::submitRepayment(
                input: [
                    'installment_id' => $target->id,
                    'installment_schedule_id' => $scheduleId,
                    'payment_date' => $date,
                    'amount' => $amount,
                    'payment_source' => $rawSource,
                    'collector_employee_id' => $user->employee?->id,
                    'payer_name' => $arguments['payer_name'] ?? $target->beneficiary_name,
                    'reference_number' => $arguments['reference_number'] ?? null,
                    'destination_type' => $arguments['destination_type'] ?? null,
                    'destination_reference' => $arguments['destination_reference'] ?? null,
                    'proof_path' => $arguments['proof_path'] ?? null,
                    'description' => $desc !== '' ? $desc : null,
                ],
                submitter: $user,
                notes: $desc !== '' ? $desc : null,
                attemptKey: 'ai-rep:'.Str::uuid()->toString(),
            );

            return [
                'success' => true,
                'message' => __('finance.installments.approval.notifications.submitted_toast', [
                    'number' => $request->request_number,
                ]),
                'record_name' => $employee->user?->name ?? '#'.$request->request_number,
                'details' => [
                    'request_number' => $request->request_number,
                    'status' => $request->status?->value,
                    'amount' => number_format($amount, 2),
                    'installment_number' => $target->installment_number,
                ],
            ];
        } catch (\Throwable $e) {
            return SmartImportFailure::forTool($this->getName(), $e);
        }
    }

    protected function resolveTargetInstallment(Employee $employee, string $installmentNumber, string $installmentDate): ?Installment
    {
        $query = fn () => Installment::query()->where('employee_id', $employee->id);

        if ($installmentNumber !== '') {
            $byNumber = $query()->where('installment_number', $installmentNumber)->first();
            if ($byNumber) {
                return $byNumber;
            }
        }

        if ($installmentDate !== '') {
            $byDate = $query()->whereDate('installment_date', $installmentDate)->orderByDesc('id')->first();
            if ($byDate) {
                return $byDate;
            }
        }

        return $query()
            ->where('remaining_amount', '>', 0)
            ->orderBy('installment_date')
            ->orderBy('id')
            ->first();
    }
}
