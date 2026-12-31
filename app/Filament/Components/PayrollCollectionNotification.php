<?php

namespace App\Filament\Components;

use App\Models\FinancialReceipt;
use App\Services\Payroll\PayrollCollectionResult;
use Filament\Notifications\Notification;

final class PayrollCollectionNotification
{
    private const PREFIX = 'finance.payroll_records.notifications.collection_';

    public static function receipt(FinancialReceipt $receipt): void
    {
        $status = PayrollCollectionResult::classify($receipt);
        $notification = Notification::make()->title(__(self::PREFIX.$status));
        ($status === 'executed' ? $notification->success() : $notification->info())->send();
    }

    public static function summary(array $result, ?string $month = null): void
    {
        $parts = [];
        if ($month !== null && $result['saved_count'] > 0) {
            $parts[] = __('finance.payroll_records.sheet.save_success_body', ['count' => $result['saved_count'], 'month' => $month]);
        }

        $counts = [];
        foreach (['executed', 'deduction_reserved', 'deduction_settled', 'pending', 'already_executed', 'skipped'] as $key) {
            $value = $result[$key] ?? 0;
            $counts[$key] = is_array($value) ? count($value) : (int) $value;
            if ($counts[$key] > 0) {
                $parts[] = __(self::PREFIX.$key.'_count', ['count' => $counts[$key]]);
            }
        }

        $failures = [...$result['failed'], ...($result['save_failed'] ?? [])];
        if ($failures !== []) {
            $parts[] = __('finance.payroll_records.sheet.result_failed', ['count' => count($failures)]);
            foreach ($failures as $failure) {
                $parts[] = __(self::PREFIX.(isset($failure['record_id']) ? 'record_error' : 'employee_error'), [
                    'id' => $failure['record_id'] ?? $failure['employee_id'],
                    'reason' => $failure['reason'],
                ]);
            }
        }

        $notification = Notification::make()->body(implode(' | ', $parts));
        $succeeded = $counts['executed'] + $counts['deduction_reserved'] + $counts['deduction_settled'] + $counts['pending'] + $counts['already_executed'];
        if ($failures !== []) {
            $partial = $succeeded > 0;
            $notification->title(__(self::PREFIX.($partial ? 'partial' : 'failed')))->persistent();
            ($partial ? $notification->warning() : $notification->danger())->send();

            return;
        }

        $notification->title(__(self::PREFIX.'summary'));
        if ($counts['skipped'] > 0) {
            $notification->warning()->send();
        } elseif ($counts['executed'] + $counts['deduction_reserved'] + $counts['deduction_settled'] > 0) {
            $notification->success()->send();
        } else {
            $notification->info()->send();
        }
    }
}
