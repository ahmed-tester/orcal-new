<?php

namespace App\Services\AI\Tools;

use App\Services\AI\Contracts\GeminiToolInterface;

class DisburseSalaryTool implements GeminiToolInterface
{
    public function getName(): string
    {
        return 'disburse_payroll_salary';
    }

    public function getDeclaration(): array
    {
        return [
            'name' => $this->getName(),
            'description' => 'التحقق من حالة مسير الراتب؛ صرف الرواتب يتم حصراً عبر إرسال طلب اعتماد الخزنة ثم مدير الإدارة.',
            'parameters' => [
                'type' => 'OBJECT',
                'properties' => [
                    'employee_identifier' => [
                        'type' => 'STRING',
                        'description' => 'اسم الموظف أو رقم الهوية الوطنية أو رقم الإقامة أو الرقم الوظيفي أو الجوال',
                    ],
                    'amount' => [
                        'type' => 'NUMBER',
                        'description' => 'المبلغ المصروف فعلياً بالريال السعودي',
                    ],
                    'payroll_month' => [
                        'type' => 'STRING',
                        'description' => 'شهر المسير المراد صرفه بصيغة YYYY-MM (مثال: 2026-10). إذا لم يحدد يُصرف لأقرب مسير مفتوح به رصيد مستحق.',
                    ],
                    'payment_date' => [
                        'type' => 'STRING',
                        'description' => 'تاريخ الصرف الفعلي بصيغة YYYY-MM-DD (الافتراضي تاريخ اليوم)',
                    ],
                    'payment_method' => [
                        'type' => 'STRING',
                        'description' => 'طريقة الصرف: bank_transfer (تحويل بنكي) أو cash (نقداً) أو cheque (شيك)',
                    ],
                    'notes' => [
                        'type' => 'STRING',
                        'description' => 'رقم الحوالة البنكية أو ملاحظات الصرف',
                    ],
                ],
                'required' => ['employee_identifier', 'amount'],
            ],
        ];
    }

    public function execute(array $arguments): array
    {
        return [
            'success' => false,
            'message' => __('financial.errors.payroll_requires_approval_workflow'),
        ];
    }
}
