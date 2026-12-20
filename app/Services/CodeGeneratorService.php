<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Model;

class CodeGeneratorService
{
    /**
     * Generate a sequential code scoped by company_id.
     *
     * @param  class-string<Model>  $modelClass  The Eloquent model class.
     * @param  string  $column  The code/number column name.
     * @param  string  $prefix  The prefix (e.g. 'EMP', 'INV', 'BR').
     * @param  int|null  $companyId  The company ID to scope the sequence.
     * @param  int  $padLength  How many digits to pad the sequence to.
     * @param  string|null  $datePart  Optional date format to include (e.g. 'Ym', 'Ymd').
     * @param  callable|null  $scopeQuery  Optional extra constraint on the counted rows,
     *                                     used when one table needs independent sequences
     *                                     (e.g. per voucher type).
     * @param  bool  $ignoreCompany  When true the sequence is not scoped by company
     *                               and the code carries no company part.
     * @param  bool  $uniqueWithinScope  Limit uniqueness to scopeQuery (departments only).
     * @param  bool  $sequenceFromMaximum  Append after the largest numeric suffix instead of counting rows.
     * @param  array<int, string>  $reservedCodes  Additional retired/archived codes that must not be reused.
     */
    public static function generate(
        string $modelClass,
        string $column,
        string $prefix,
        ?int $companyId = null,
        int $padLength = 4,
        ?string $datePart = null,
        ?callable $scopeQuery = null,
        bool $ignoreCompany = false,
        bool $uniqueWithinScope = false,
        bool $sequenceFromMaximum = false,
        array $reservedCodes = [],
    ): string {
        $companyId = $ignoreCompany ? null : ($companyId ?: static::resolveCompanyId());
        $scopedByCompany = ! $ignoreCompany && static::modelHasCompanyId($modelClass);

        // Count existing records for this company to determine next sequence
        $query = $modelClass::withoutGlobalScopes()
            ->whereNotNull($column)
            ->where($column, '!=', '');

        if ($scopedByCompany) {
            $query->where('company_id', $companyId);
        }

        if ($scopeQuery) {
            $scopeQuery($query);
        }

        if ($sequenceFromMaximum) {
            $maxExisting = static::maximumSequence($query->pluck($column)->all());
            $maxReserved = $reservedCodes !== [] ? static::maximumSequence($reservedCodes) : 0;
            $nextSeq = max($maxExisting, $maxReserved) + 1;
        } else {
            $nextSeq = $query->count() + 1;
        }

        $uniqueQuery = $uniqueWithinScope ? clone $query : $modelClass::withoutGlobalScopes();
        $reservedLookup = $reservedCodes !== [] ? array_flip($reservedCodes) : [];

        $code = static::buildCode($prefix, $companyId, $nextSeq, $padLength, $datePart, $scopedByCompany);

        // Table-wide uniqueness remains the default for all existing callers.
        while (isset($reservedLookup[$code]) || (clone $uniqueQuery)->where($column, $code)->exists()) {
            $nextSeq++;
            $code = static::buildCode($prefix, $companyId, $nextSeq, $padLength, $datePart, $scopedByCompany);
        }

        return $code;
    }

    /** @param array<int, string> $codes */
    protected static function maximumSequence(array $codes): int
    {
        $maximum = 0;
        foreach ($codes as $code) {
            if (preg_match('/-([0-9]+)$/D', $code, $matches)) {
                $maximum = max($maximum, (int) $matches[1]);
            }
        }

        return $maximum;
    }

    /**
     * Build the formatted code string.
     *
     * Format: PREFIX-C{companyId}-{datePart}-{sequence}
     */
    protected static function buildCode(
        string $prefix,
        ?int $companyId,
        int $seq,
        int $padLength,
        ?string $datePart,
        bool $includeCompanyId,
    ): string {
        $parts = [$prefix];

        if ($includeCompanyId && $companyId) {
            $parts[] = 'C'.$companyId;
        }

        if ($datePart) {
            $parts[] = date($datePart);
        }

        $parts[] = str_pad((string) $seq, $padLength, '0', STR_PAD_LEFT);

        return implode('-', $parts);
    }

    /**
     * Resolve the current user's company ID as a fallback.
     */
    protected static function resolveCompanyId(): ?int
    {
        return CompanyFormService::getDefaultCompanyId();
    }

    /**
     * Check if the model's table has a company_id column.
     */
    protected static function modelHasCompanyId(string $modelClass): bool
    {
        static $cache = [];

        if (! isset($cache[$modelClass])) {
            $instance = new $modelClass;
            $cache[$modelClass] = in_array('company_id', $instance->getFillable());
        }

        return $cache[$modelClass];
    }
}
