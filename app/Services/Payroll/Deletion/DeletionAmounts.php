<?php

namespace App\Services\Payroll\Deletion;

class DeletionAmounts
{
    public static function toHalalas(mixed $amount): int
    {
        return (int) round((float) ($amount ?? 0) * 100);
    }

    public static function fromHalalas(int $halalas): float
    {
        return round($halalas / 100, 2);
    }
}
