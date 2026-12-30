<?php

namespace App\Enums\Payroll;

enum PayrollRowUpdateStatus
{
    case UPDATED;
    case INVALID;
    case PROTECTED_ROW;
    case CONFLICTED;
    case NOT_FOUND;
}
