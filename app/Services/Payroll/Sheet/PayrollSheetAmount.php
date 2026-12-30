<?php

namespace App\Services\Payroll\Sheet;

final readonly class PayrollSheetAmount
{
    private function __construct(public float $value) {}

    public static function parse(mixed $input): ?self
    {
        if (! is_numeric($input)) {
            return null;
        }

        $value = (float) $input;
        if (! is_finite($value) || $value < 0) {
            return null;
        }

        return new self(round($value, 2));
    }
}
