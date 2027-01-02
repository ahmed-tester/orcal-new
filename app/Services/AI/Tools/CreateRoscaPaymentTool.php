<?php

namespace App\Services\AI\Tools;

use App\Enums\FundPaymentStatus;
use App\Models\RoscaFundMember;
use App\Services\AI\Contracts\GeminiToolInterface;
use App\Services\AI\SharedFundImport;
use App\Services\AI\SmartImportFailure;
use App\Services\Financial\Funds\RoscaFundService;
use Carbon\Carbon;

class CreateRoscaPaymentTool implements GeminiToolInterface
{
    public function getName(): string
    {
        return 'create_rosca_payment';
    }

    public function getDeclaration(): array
    {
        return [
            'name' => $this->getName(),
            'description' => 'تسجيل سداد دفعة أو قسط شهري لمشترك في الجمعية المالية.',
            'parameters' => [
                'type' => 'OBJECT',
                'properties' => [
                    'member_identifier' => [
                        'type' => 'STRING',
                        'description' => 'اسم المشترك أو رقم عضويته أو هويته في الجمعية المالية',
                    ],
                    'amount' => [
                        'type' => 'NUMBER',
                        'description' => 'المبلغ المسدد بالريال السعودي',
                    ],
                    'period_month' => [
                        'type' => 'STRING',
                        'description' => 'شهر القسط أو الدفعة بصيغة YYYY-MM (مثال: 2026-10)',
                    ],
                    'payment_date' => [
                        'type' => 'STRING',
                        'description' => 'تاريخ السداد الفعلي بصيغة YYYY-MM-DD (الافتراضي اليوم)',
                    ],
                    'notes' => [
                        'type' => 'STRING',
                        'description' => 'ملاحظات الدفعة',
                    ],
                ],
                'required' => ['member_identifier', 'amount'],
            ],
        ];
    }

    public function execute(array $arguments): array
    {
        try {
            $ident = trim($arguments['member_identifier'] ?? '');
            $amount = (float) ($arguments['amount'] ?? 0);

            if (empty($ident) || $amount <= 0) {
                return ['success' => false, 'message' => 'بيانات المشترك ومبلغ السداد مطلوبان.'];
            }

            $member = SharedFundImport::member(RoscaFundMember::class, $ident);
            if (! $member) {
                return ['success' => false, 'message' => __('smart_import.security.ambiguous_member')];
            }

            $monthDate = ! empty($arguments['period_month']) ? Carbon::parse($arguments['period_month'])->startOfMonth()->toDateString() : date('Y-m-01');
            $payDate = ! empty($arguments['payment_date']) ? $arguments['payment_date'] : date('Y-m-d');

            if ($member->roscaFund?->start_date === null) {
                return ['success' => false, 'message' => __('funds.rosca_fund_payments.validation.fund_start_date_required')];
            }

            $start = $member->roscaFund->start_date->copy()->startOfMonth();
            $order = (int) $start->diffInMonths(Carbon::parse($monthDate), false) + 1;
            if ($order < 1 || $order > $member->installments_count) {
                return ['success' => false, 'message' => __('smart_import.security.invalid_period')];
            }

            $payment = RoscaFundService::savePayment([
                'installment_order' => $order,
                'rosca_fund_id' => $member->rosca_fund_id,
                'rosca_fund_member_id' => $member->id,
                'period_month' => $monthDate,
                'scheduled_amount' => (float) $member->monthly_installment,
                'paid_amount' => $amount,
                'payment_status' => FundPaymentStatus::PAID,
                'payment_date' => $payDate,
                'received_by' => auth()->id(),
                'notes' => $arguments['notes'] ?? 'استيراد ذكي — قسط جمعية',
            ]);

            return [
                'success' => true,
                'message' => 'تم تسجيل سداد قسط جمعية بمبلغ ('.number_format($amount, 2)." ر.س) للمشترك ({$member->full_name}) بنجاح عن شهر (".date('Y-m', strtotime($monthDate)).').',
                'payment_id' => $payment->id,
                'name' => "سداد قسط: {$member->full_name}",
            ];
        } catch (\Throwable $e) {
            return SmartImportFailure::forTool($this->getName(), $e);
        }
    }
}
