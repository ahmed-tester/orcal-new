<?php

namespace App\Services\Payroll\Sheet;

final readonly class PayrollSelectionResult
{
    /** @param  array<int, bool> $checkedEmployees */
    public function __construct(
        public array $checkedEmployees,
        public int $selectedForActionCount,
        public float $selectedForActionAmount,
    ) {}
}
