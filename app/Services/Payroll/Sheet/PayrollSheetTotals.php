<?php

namespace App\Services\Payroll\Sheet;

final readonly class PayrollSheetTotals
{
    public function __construct(
        public int $employees,
        public float $basic,
        public float $additional,
        public float $deduction,
        public float $net,
        public float $paid,
        public float $pending,
        public float $underApproval,
    ) {}

    /**
     * @return array{
     *     totalEmployees: int,
     *     totalBasicAmount: float,
     *     totalAdditionalAmount: float,
     *     totalDeductionAmount: float,
     *     totalNetAmount: float,
     *     totalPaidAmount: float,
     *     totalPendingAmount: float,
     *     totalUnderApprovalAmount: float,
     * }
     */
    public function toArray(): array
    {
        return [
            'totalEmployees' => $this->employees,
            'totalBasicAmount' => $this->basic,
            'totalAdditionalAmount' => $this->additional,
            'totalDeductionAmount' => $this->deduction,
            'totalNetAmount' => $this->net,
            'totalPaidAmount' => $this->paid,
            'totalPendingAmount' => $this->pending,
            'totalUnderApprovalAmount' => $this->underApproval,
        ];
    }
}
