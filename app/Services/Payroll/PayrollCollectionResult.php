<?php

namespace App\Services\Payroll;

use App\Enums\FinancialReceiptStatus;
use App\Models\FinancialReceipt;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Throwable;

final class PayrollCollectionResult
{
    public static function classify(FinancialReceipt $receipt): string
    {
        // recordFor returns the locked existing model on an idempotent retry.
        if (! $receipt->wasRecentlyCreated) {
            return 'already_executed';
        }

        return $receipt->status === FinancialReceiptStatus::PENDING_CONFIRMATION ? 'pending' : 'executed';
    }

    public static function failureReason(Throwable $error): string
    {
        if ($error instanceof ValidationException) {
            return $error->validator->errors()->first() ?: __('finance.payroll_records.actions.bulk_collect_unexpected_error');
        }

        if ($error instanceof AuthorizationException) {
            return __('financial.errors.unauthorized_action');
        }

        report($error);

        return __('finance.payroll_records.actions.bulk_collect_unexpected_error');
    }
}
