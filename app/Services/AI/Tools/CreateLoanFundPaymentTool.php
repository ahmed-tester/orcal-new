<?php

namespace App\Services\AI\Tools;

use App\Models\LoanFundLoan;
use App\Models\LoanFundLoanPayment;
use App\Services\AI\Contracts\GeminiToolInterface;
use App\Services\AI\SmartImportFailure;
use Illuminate\Support\Facades\DB;

class CreateLoanFundPaymentTool implements GeminiToolInterface
{
    public function getName(): string
    {
        return 'create_loan_fund_payment';
    }

    public function getDeclaration(): array
    {
        return [
            'name' => $this->getName(),
            'description' => 'تسجيل إيصال سداد أو دفعة من أقساط قروض الصندوق لمشترك مع تحديث الرصيد المتبقي للقرض.',
            'parameters' => [
                'type' => 'OBJECT',
                'properties' => [
                    'member_identifier' => [
                        'type' => 'STRING',
                        'description' => 'اسم المشترك أو رقم عضويته أو رقم القرض',
                    ],
                    'amount' => [
                        'type' => 'NUMBER',
                        'description' => 'المبلغ المسدد بالريال السعودي',
                    ],
                    'payment_date' => [
                        'type' => 'STRING',
                        'description' => 'تاريخ السداد بصيغة YYYY-MM-DD (الافتراضي اليوم)',
                    ],
                    'notes' => [
                        'type' => 'STRING',
                        'description' => 'ملاحظات السداد',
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

            return DB::transaction(function () use ($ident, $amount, $arguments): array {
                $loans = LoanFundLoan::where('is_closed', false)
                    ->where(function ($query) use ($ident) {
                        $query->where('loan_number', $ident)
                            ->when(ctype_digit($ident), fn ($q) => $q->orWhere('loan_fund_member_id', (int) $ident))
                            ->orWhereHas('member', fn ($q) => $q->where('full_name', $ident)->orWhere('national_id', $ident));
                    })->limit(2)->lockForUpdate()->get();

                if ($loans->count() !== 1) {
                    return ['success' => false, 'message' => __('smart_import.security.ambiguous_member')];
                }
                $loan = $loans->first();
                if ($amount > (float) $loan->remaining_amount) {
                    return ['success' => false, 'message' => __('financial.errors.invalid_amount')];
                }
                $payDate = ! empty($arguments['payment_date']) ? $arguments['payment_date'] : date('Y-m-d');
                $payment = LoanFundLoanPayment::create([
                    'loan_fund_loan_id' => $loan->id,
                    'loan_fund_member_id' => $loan->loan_fund_member_id,
                    'installment_date' => $payDate,
                    'scheduled_amount' => $loan->monthly_installment,
                    'collected_amount' => $amount,
                    'received_by' => auth()->id(),
                    'notes' => $arguments['notes'] ?? 'استيراد ذكي — سداد قسط صندوق',
                ]);

                // The payment model recalculates the loan from its persisted vouchers.
                $newRemaining = $payment->remaining_balance;
                $memberName = $loan->member?->full_name ?? "#{$loan->loan_fund_member_id}";

                return [
                    'success' => true,
                    'message' => 'تم تسجيل سداد قسط بمبلغ ('.number_format($amount, 2)." ر.س) للمشترك ({$memberName}) بنجاح بسند #{$payment->voucher_number}. المتبقي من القرض: ".number_format($newRemaining, 2).' ر.س',
                    'payment_id' => $payment->id,
                    'name' => "سداد قسط #{$payment->voucher_number}",
                ];
            });
        } catch (\Throwable $e) {
            return SmartImportFailure::forTool($this->getName(), $e);
        }
    }
}
