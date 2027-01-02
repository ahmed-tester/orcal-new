<?php

namespace App\Services\Payroll\Sheet;

enum PayrollCollectionChoiceType: string
{
    case CASH = 'cash';
    case BANK_TRANSFER = 'bank_transfer';
    case SALARY_DEDUCTION = 'salary_deduction';

    public function isReceipt(): bool
    {
        return $this === self::CASH || $this === self::BANK_TRANSFER;
    }

    public function isSalaryDeduction(): bool
    {
        return $this === self::SALARY_DEDUCTION;
    }
}
