<?php

namespace App\Services\Payroll\Deletion;

use App\Models\Payroll\PayrollRecord;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

final class DeletionGuards
{
    /**
     * @param  list<int>  $expectedIds
     * @param  Collection<int, PayrollRecord>  $found
     */
    public static function assertAllRecordsFound(array $expectedIds, Collection $found): void
    {
        $missing = array_values(array_diff($expectedIds, $found->keys()->map(fn ($id): int => (int) $id)->all()));
        if ($missing !== []) {
            throw ValidationException::withMessages([
                'record_ids' => __('finance.payroll_records.permanent_deletion.errors.records_not_found'),
            ]);
        }
    }

    // Eloquent may veto saving/creating by returning false without throwing.
    public static function requireWrite(bool $saved): void
    {
        if (! $saved) {
            throw ValidationException::withMessages([
                'payroll_record' => __('finance.payroll_records.permanent_deletion.errors.write_failed'),
            ]);
        }
    }

    public static function throwPreviewChanged(): never
    {
        throw ValidationException::withMessages([
            'preview_fingerprint' => __('finance.payroll_records.permanent_deletion.errors.preview_changed'),
        ]);
    }
}
