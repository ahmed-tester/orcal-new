<?php

namespace App\Services\Payroll\Sheet;

final readonly class PayrollBulkUpdateResult
{
    /** @param  array<int, array<string, mixed>> $rows */
    public function __construct(
        public array $rows,
        public float $amount,
        public int $updatedCount,
        public int $skippedProtectedCount,
        public int $skippedConflictCount,
    ) {}
}
