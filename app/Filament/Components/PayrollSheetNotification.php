<?php

namespace App\Filament\Components;

use Filament\Notifications\Notification;
use Illuminate\Support\HtmlString;

final class PayrollSheetNotification
{
    public static function skippedEmployeesFingerprint(array $skippedEmployees): ?string
    {
        if ($skippedEmployees === []) {
            return null;
        }

        $sorted = collect($skippedEmployees)->sortBy('employee_id')->values()->all();

        return hash('sha256', json_encode($sorted, JSON_THROW_ON_ERROR));
    }

    public static function buildSkippedEmployeesBody(array $skippedEmployees): HtmlString
    {
        $sorted = collect($skippedEmployees)->sortBy('employee_id')->values();
        $grouped = $sorted->groupBy(fn (array $item): string => trim((string) ($item['message'] ?? '')));
        $separator = __('finance.payroll_records.sheet.list_separator');
        $blocks = [];

        foreach ($grouped as $reason => $items) {
            $previewNames = $items
                ->take(3)
                ->map(fn (array $item): string => e(trim(($item['name'] ?? '').' ('.($item['employee_number'] ?? '#'.$item['employee_id']).')')))
                ->all();
            $remaining = $items->count() - count($previewNames);
            $namesLine = implode($separator, $previewNames);
            if ($remaining > 0) {
                $namesLine .= ' <strong>'.e(__('finance.payroll_records.sheet.skipped_employees_more', ['count' => $remaining])).'</strong>';
            }

            $blocks[] = '<div style="padding:0.45rem 0.6rem;border-radius:0.5rem;background:rgba(245,158,11,0.08);border:1px solid rgba(245,158,11,0.25);">'
                .'<div style="font-weight:700;font-size:0.8rem;margin-bottom:0.2rem;">'.e($reason).' <span style="opacity:0.75;">('.$items->count().')</span></div>'
                .'<div style="font-size:0.76rem;line-height:1.5;opacity:0.9;">'.$namesLine.'</div>'
                .'</div>';
        }

        return new HtmlString(
            '<div style="display:flex;flex-direction:column;gap:0.45rem;max-height:14rem;overflow-y:auto;margin-top:0.25rem;">'
            .implode('', $blocks)
            .'</div>'
        );
    }

    public static function skippedEmployees(string $notificationId, array $skippedEmployees): void
    {
        Notification::make($notificationId)
            ->title(__('finance.payroll_records.sheet.skipped_employees_title', ['count' => count($skippedEmployees)]))
            ->body(self::buildSkippedEmployeesBody($skippedEmployees))
            ->warning()
            ->persistent()
            ->send();
    }

    /**
     * @return array{title: string, body: string, hasFailures: bool}
     */
    public static function buildPayrollSummary(array $result, string $operationType, string $payrollMonth): array
    {
        $hasFailures = $result['failed'] !== [] || $result['save_failed'] !== [];
        $opLabel = $operationType === 'payroll'
            ? __('finance.payroll_records.sheet.op_payroll')
            : __('finance.payroll_records.sheet.op_collection');

        $summaryParts = [
            __('finance.payroll_records.sheet.save_success_body', ['count' => $result['saved_count'], 'month' => $payrollMonth]),
            __('finance.payroll_records.sheet.result_executed', ['count' => count($result['executed'])]),
        ];

        if (! empty($result['approval_request'])) {
            $summaryParts[] = __('financial.approval.submitted_number', ['number' => $result['approval_request']->request_number]);
        }
        if ($result['already_executed'] !== []) {
            $summaryParts[] = __('finance.payroll_records.sheet.result_already_executed', ['count' => count($result['already_executed'])]);
        }
        if ($result['pending'] !== []) {
            $summaryParts[] = __('finance.payroll_records.sheet.result_pending', ['count' => count($result['pending'])]);
        }

        $failureReasons = collect([...$result['failed'], ...$result['save_failed']])
            ->map(fn (array $item): string => trim((string) ($item['reason'] ?? $item['error'] ?? '')))
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($hasFailures) {
            $summaryParts[] = __('finance.payroll_records.sheet.result_failed', ['count' => count($result['failed']) + count($result['save_failed'])]);
            if ($failureReasons !== []) {
                $summaryParts[] = __('finance.payroll_records.sheet.result_reason', ['reason' => implode(' — ', $failureReasons)]);
            }
        }

        return [
            'title' => __($hasFailures ? 'finance.payroll_records.sheet.save_incomplete_title' : 'finance.payroll_records.sheet.save_success_title', ['op' => $opLabel]),
            'body' => implode(' | ', $summaryParts),
            'hasFailures' => $hasFailures,
        ];
    }

    public static function payrollSummary(array $result, string $operationType, string $payrollMonth): void
    {
        $payload = self::buildPayrollSummary($result, $operationType, $payrollMonth);
        $notification = Notification::make()
            ->title($payload['title'])
            ->body($payload['body']);

        if ($payload['hasFailures']) {
            $notification->warning()->persistent()->send();
        } else {
            $notification->success()->send();
        }
    }

    public static function bulkAmountInvalid(string $operationType): void
    {
        $isCollection = $operationType === 'collection';

        Notification::make()
            ->title($isCollection
                ? __('finance.payroll_records.sheet.bulk_collection_invalid')
                : __('finance.payroll_records.sheet.bulk_salary_invalid'))
            ->warning()
            ->send();
    }

    /**
     * @return array{title: string, body: string, level: 'warning'|'success'}
     */
    public static function buildBulkAmountPayload(
        string $operationType,
        float $amount,
        int $updatedCount,
        int $skippedProtectedCount,
        int $skippedConflictCount,
    ): array {
        $isCollection = $operationType === 'collection';
        $body = __($isCollection
            ? 'finance.payroll_records.sheet.bulk_collection_applied_body'
            : 'finance.payroll_records.sheet.bulk_salary_applied_body', [
                'amount' => number_format($amount, 2),
                'count' => $updatedCount,
            ]);

        if ($skippedProtectedCount > 0) {
            $body .= ' — '.__('finance.payroll_records.sheet.bulk_salary_skipped_protected', ['count' => $skippedProtectedCount]);
        }
        if ($skippedConflictCount > 0) {
            $body .= ' - '.__('finance.payroll_records.sheet.bulk_salary_skipped_conflicted', ['count' => $skippedConflictCount]);
        }

        if ($updatedCount === 0) {
            return [
                'title' => $skippedConflictCount > 0
                    ? __('finance.payroll_records.sheet.row_conflict_warning')
                    : __('finance.payroll_records.sheet.bulk_none_updated'),
                'body' => $body,
                'level' => 'warning',
            ];
        }

        return [
            'title' => $isCollection
                ? __('finance.payroll_records.sheet.bulk_collection_applied_title')
                : __('finance.payroll_records.sheet.bulk_salary_applied_title'),
            'body' => $body,
            'level' => 'success',
        ];
    }

    public static function bulkAmountApplied(
        string $operationType,
        float $amount,
        int $updatedCount,
        int $skippedProtectedCount,
        int $skippedConflictCount,
    ): void {
        $payload = self::buildBulkAmountPayload(
            $operationType,
            $amount,
            $updatedCount,
            $skippedProtectedCount,
            $skippedConflictCount,
        );

        $notification = Notification::make()
            ->title($payload['title'])
            ->body($payload['body']);

        if ($payload['level'] === 'warning') {
            $notification->warning()->send();
        } else {
            $notification->success()->send();
        }
    }
}
