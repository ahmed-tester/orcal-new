<?php

namespace App\Services\Financial\Approvals;

use App\Models\Payroll\FinancialApprovalRequest;
use App\Services\Financial\Approvals\Contracts\FinancialApprovalSourceHandler;
use App\Services\Installments\InstallmentApprovalSourceHandler;
use App\Services\Payroll\PayrollApprovalSourceHandler;
use App\Services\Violations\ViolationApprovalSourceHandler;
use Illuminate\Validation\ValidationException;

class ApprovalHandlerRegistry
{
    /**
     * Explicit source handler map. Unknown source types are rejected with no fallback.
     *
     * @var array<string, class-string<FinancialApprovalSourceHandler>>
     */
    private static array $handlers = [
        FinancialApprovalRequest::SOURCE_PAYROLL => PayrollApprovalSourceHandler::class,
        FinancialApprovalRequest::SOURCE_VIOLATION_TRANSACTION => ViolationApprovalSourceHandler::class,
        FinancialApprovalRequest::SOURCE_INSTALLMENT => InstallmentApprovalSourceHandler::class,
    ];

    public static function has(string $sourceType): bool
    {
        return isset(static::$handlers[$sourceType]);
    }

    public static function for(?string $sourceType): FinancialApprovalSourceHandler
    {
        $key = trim((string) $sourceType);
        $class = static::$handlers[$key] ?? null;

        if (! $class || ! class_exists($class)) {
            throw ValidationException::withMessages([
                'source_type' => __('financial.errors.unsupported_approval_source'),
            ]);
        }

        return app($class);
    }

    /**
     * @return array<string, FinancialApprovalSourceHandler>
     */
    public static function all(): array
    {
        $resolved = [];

        foreach (static::$handlers as $sourceType => $class) {
            if (class_exists($class)) {
                $resolved[$sourceType] = app($class);
            }
        }

        return $resolved;
    }

    /**
     * @return list<string>
     */
    public static function sourceTypes(): array
    {
        return array_keys(static::$handlers);
    }

    /**
     * @return array<string, string>
     */
    public static function sourceOptions(): array
    {
        $options = [];
        foreach (static::all() as $sourceType => $handler) {
            $options[$sourceType] = $handler->sourceLabel();
        }

        return $options;
    }
}
