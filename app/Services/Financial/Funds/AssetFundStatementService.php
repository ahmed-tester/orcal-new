<?php

namespace App\Services\Financial\Funds;

use App\Enums\AssetFundVoucherType;
use App\Models\AssetFundVoucher;
use App\Models\Company;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Single source of truth for the asset fund statement:
 * column definitions (screen + PDF), selectable cards and totals.
 */
class AssetFundStatementService
{
    /**
     * Detect available establishment and contractor filter options for a fund
     * based on its actual vouchers.
     *
     * @return array{companies: array<string, string>, contractors: array<string, string>}
     */
    public static function fundFilterOptions(int $fundId): array
    {
        $vouchers = AssetFundVoucher::query()
            ->with('company:id,trade_name,trade_name_en')
            ->where('asset_fund_id', $fundId)
            ->get(['id', 'type', 'source_type', 'company_id', 'party_name', 'contractor_name']);

        $companies = [];
        $contractors = [];

        foreach ($vouchers as $voucher) {
            $type = $voucher->type instanceof AssetFundVoucherType
                ? $voucher->type->value
                : (string) $voucher->type;

            if ($voucher->company_id && $voucher->company) {
                $label = trim((string) ($voucher->company->trade_name ?: $voucher->company->trade_name_en));
                if ($label !== '') {
                    $companies['company:'.$voucher->company_id] = $label;
                }
            } elseif ($type === AssetFundVoucherType::DEPOSIT->value && filled($voucher->party_name)) {
                $label = trim((string) $voucher->party_name);
                if ($label !== '') {
                    $companies['free:'.$label] = $label;
                }
            }

            if (filled($voucher->contractor_name)) {
                $contractor = trim((string) $voucher->contractor_name);
                if ($contractor !== '') {
                    $contractors[$contractor] = $contractor;
                }
            }
        }

        $collator = new \Collator('ar');
        $collator->setAttribute(\Collator::NUMERIC_COLLATION, \Collator::ON);

        uasort($companies, fn (string $a, string $b): int => $collator->compare($a, $b));
        uasort($contractors, fn (string $a, string $b): int => $collator->compare($a, $b));

        return [
            'companies' => $companies,
            'contractors' => $contractors,
        ];
    }

    /**
     * Apply mutually-exclusive establishment or contractor filter to a statement voucher query.
     * Matches direct fields (company_id, party_name, contractor_name) and linkedDepositVoucher;
     * intentionally excludes notes.
     */
    public static function applyPartyFilter(
        Builder $query,
        string $voucherType,
        ?string $companyFilter,
        ?string $contractorFilter,
    ): Builder {
        $companyFilter = is_string($companyFilter) ? trim($companyFilter) : '';
        $contractorFilter = is_string($contractorFilter) ? trim($contractorFilter) : '';

        if ($companyFilter !== '') {
            return self::applyCompanyFilter($query, $voucherType, $companyFilter);
        }

        if ($contractorFilter !== '') {
            return self::applyContractorFilter($query, $voucherType, $contractorFilter);
        }

        return $query;
    }

    /**
     * Resolve display metadata for the active party filter (used in PDF header).
     *
     * @return array{type: 'company'|'contractor', label: string}|null
     */
    public static function resolvePartyFilterLabel(
        int $fundId,
        ?string $companyFilter,
        ?string $contractorFilter,
    ): ?array {
        $companyFilter = is_string($companyFilter) ? trim($companyFilter) : '';
        $contractorFilter = is_string($contractorFilter) ? trim($contractorFilter) : '';

        if ($companyFilter !== '') {
            $options = self::fundFilterOptions($fundId)['companies'];
            if (isset($options[$companyFilter])) {
                return ['type' => 'company', 'label' => $options[$companyFilter]];
            }

            if (str_starts_with($companyFilter, 'company:')) {
                $companyId = (int) substr($companyFilter, 8);
                if ($companyId > 0) {
                    $company = Company::query()->find($companyId, ['id', 'trade_name', 'trade_name_en']);
                    if ($company) {
                        $label = trim((string) ($company->trade_name ?: $company->trade_name_en));
                        if ($label !== '') {
                            return ['type' => 'company', 'label' => $label];
                        }
                    }
                }
            } elseif (str_starts_with($companyFilter, 'free:')) {
                $freeName = trim(substr($companyFilter, 5));
                if ($freeName !== '') {
                    return ['type' => 'company', 'label' => $freeName];
                }
            }

            return null;
        }

        if ($contractorFilter !== '') {
            return ['type' => 'contractor', 'label' => $contractorFilter];
        }

        return null;
    }

    private static function applyCompanyFilter(Builder $query, string $voucherType, string $companyFilter): Builder
    {
        if (str_starts_with($companyFilter, 'company:')) {
            $companyId = (int) substr($companyFilter, 8);
            if ($companyId <= 0) {
                return $query->whereRaw('1 = 0');
            }

            $company = Company::query()->find($companyId, ['id', 'trade_name', 'trade_name_en']);
            $companyName = trim((string) ($company?->trade_name ?: $company?->trade_name_en ?: ''));

            if ($voucherType === 'withdrawal') {
                return $query->where(function (Builder $q) use ($companyId, $companyName) {
                    $q->where('company_id', $companyId);

                    if ($companyName !== '') {
                        $q->orWhereRaw('TRIM(party_name) = ?', [$companyName]);
                    }

                    $q->orWhereHas('linkedDepositVoucher', function (Builder $dep) use ($companyId, $companyName) {
                        $dep->where('company_id', $companyId);
                        if ($companyName !== '') {
                            $dep->orWhere(function (Builder $free) use ($companyName) {
                                $free->whereNull('company_id')
                                    ->whereRaw('TRIM(party_name) = ?', [$companyName]);
                            });
                        }
                    });
                });
            }

            return $query->where(function (Builder $q) use ($companyId, $companyName) {
                $q->where('company_id', $companyId);
                if ($companyName !== '') {
                    $q->orWhere(function (Builder $free) use ($companyName) {
                        $free->whereNull('company_id')
                            ->whereRaw('TRIM(party_name) = ?', [$companyName]);
                    });
                }
            });
        }

        if (str_starts_with($companyFilter, 'free:')) {
            $freeName = trim(substr($companyFilter, 5));
            if ($freeName === '') {
                return $query->whereRaw('1 = 0');
            }

            if ($voucherType === 'withdrawal') {
                return $query->where(function (Builder $q) use ($freeName) {
                    $q->whereRaw('TRIM(party_name) = ?', [$freeName])
                        ->orWhereHas('linkedDepositVoucher', function (Builder $dep) use ($freeName) {
                            $dep->whereNull('company_id')
                                ->whereRaw('TRIM(party_name) = ?', [$freeName]);
                        });
                });
            }

            return $query->whereNull('company_id')
                ->whereRaw('TRIM(party_name) = ?', [$freeName]);
        }

        return $query->whereRaw('1 = 0');
    }

    private static function applyContractorFilter(Builder $query, string $voucherType, string $contractorName): Builder
    {
        if ($voucherType === 'withdrawal') {
            return $query->where(function (Builder $q) use ($contractorName) {
                $q->whereRaw('TRIM(party_name) = ?', [$contractorName])
                    ->orWhereRaw('TRIM(contractor_name) = ?', [$contractorName])
                    ->orWhereHas('linkedDepositVoucher', function (Builder $dep) use ($contractorName) {
                        $dep->whereRaw('TRIM(contractor_name) = ?', [$contractorName]);
                    });
            });
        }

        return $query->whereRaw('TRIM(contractor_name) = ?', [$contractorName]);
    }

    public static function canSort(string $table, string $column): bool
    {
        return match ($table) {
            'deposit' => in_array($column, ['contractor', 'company_name', 'gross_amount', 'date'], true),
            'withdrawal' => in_array($column, ['payee', 'reason', 'amount_without_tax', 'date', 'linked_deposit'], true),
            default => false,
        };
    }

    public static function resolveSort(string $table, mixed $sort, array $visible): ?string
    {
        if (! is_string($sort)) {
            return null;
        }

        [$column, $direction] = array_pad(explode(':', $sort, 2), 2, null);

        return self::canSort($table, $column) && in_array($column, $visible, true)
            && in_array($direction, ['asc', 'desc'], true) ? $sort : null;
    }

    public static function sortVouchers(Collection $rows, string $table, ?string $sort): Collection
    {
        [$column, $direction] = explode(':', $sort ?? 'date:asc');
        if (! self::canSort($table, $column)) {
            $column = 'date';
            $direction = 'asc';
        }

        $collator = null;
        if (in_array($column, ['contractor', 'company_name', 'payee', 'reason', 'linked_deposit'], true)) {
            $collator = new \Collator('ar');
            $collator->setAttribute(\Collator::NUMERIC_COLLATION, \Collator::ON);
        }

        return $rows->sortBy(function (AssetFundVoucher $row) use ($column, $collator) {
            $value = match ($column) {
                'contractor' => $row->contractor_name,
                'company_name' => $row->party_name ?: ($row->company?->trade_name ?? $row->company?->name),
                'gross_amount' => $row->gross_amount,
                'payee' => $row->party_name,
                'reason' => $row->expense_reason,
                'amount_without_tax' => $row->amount_without_tax,
                'linked_deposit' => $row->linkedDepositVoucher?->voucher_number,
                default => $row->voucher_date?->getTimestamp(),
            };

            if ($collator !== null) {
                $value = blank($value) ? null : $collator->getSortKey(trim((string) $value));
            }

            return [$value !== null, $value, $row->getKey()];
        }, SORT_REGULAR, $direction === 'desc')->values();
    }

    /**
     * All selectable columns of the deposit table, in display order.
     *
     * @return array<string, array{label: string, width?: string, html: callable, total?: callable}>
     */
    public static function depositColumns(): array
    {
        return [
            'serial' => [
                'label' => __('asset_funds.statement.cols.serial'),
                'width' => '30px',
                'html' => fn (AssetFundVoucher $row, int $index): string => (string) ($index + 1),
            ],
            'contractor' => [
                'label' => __('asset_funds.statement.cols.contractor'),
                'html' => fn (AssetFundVoucher $row): string => e($row->contractor_name ?: '—'),
            ],
            'company_name' => [
                'label' => __('asset_funds.statement.cols.company_name'),
                'html' => fn (AssetFundVoucher $row): string => e(
                    $row->party_name ?: ($row->company?->trade_name ?? $row->company?->name ?? '—')
                ),
            ],
            'gross_amount' => [
                'label' => __('asset_funds.statement.cols.gross_amount'),
                'width' => '70px',
                'html' => fn (AssetFundVoucher $row): string => '<span style="font-weight:700">'
                    .($row->gross_amount !== null ? number_format((float) $row->gross_amount, 2) : '—')
                    .'</span>',
                'total' => fn (array $summary): string => number_format($summary['gross_amount'], 2),
            ],
            'tax_amount' => [
                'label' => __('asset_funds.statement.cols.tax_amount'),
                'width' => '70px',
                'html' => fn (AssetFundVoucher $row): string => number_format((float) ($row->tax_amount ?? 0), 2),
                'total' => fn (array $summary): string => number_format($summary['tax_amount'], 2),
            ],
            'net_after_tax' => [
                'label' => __('asset_funds.statement.cols.net_after_tax'),
                'width' => '75px',
                'html' => fn (AssetFundVoucher $row): string => '<span style="font-weight:700">'
                    .($row->net_after_tax !== null ? number_format((float) $row->net_after_tax, 2) : '—')
                    .'</span>',
                'total' => fn (array $summary): string => number_format($summary['net_after_tax'], 2),
            ],
            'retention_pct' => [
                'label' => __('asset_funds.statement.cols.retention_pct'),
                'width' => '80px',
                'html' => fn (AssetFundVoucher $row): string => self::amountWithPercentage(
                    $row->retention_amount,
                    $row->retention_percentage,
                ),
                'total' => fn (array $summary): string => number_format($summary['retention_amount'], 2),
            ],
            'fund_share_pct' => [
                'label' => __('asset_funds.statement.cols.fund_share_pct'),
                'width' => '80px',
                'html' => fn (AssetFundVoucher $row): string => self::amountWithPercentage(
                    $row->fund_share_amount,
                    $row->fund_share_percentage,
                ),
                'total' => fn (array $summary): string => number_format($summary['fund_share_amount'], 2),
            ],
            'net_after_deductions' => [
                'label' => __('asset_funds.statement.cols.net_after_deductions'),
                'width' => '85px',
                'html' => fn (AssetFundVoucher $row): string => '<span style="font-weight:800;color:#16a34a">'
                    .number_format((float) $row->total_amount, 2)
                    .'</span>',
                'total' => fn (array $summary): string => '<span style="color:#16a34a">'
                    .number_format($summary['net_after_deductions'], 2)
                    .'</span>',
            ],
            'date' => [
                'label' => __('asset_funds.statement.cols.date'),
                'width' => '70px',
                'html' => fn (AssetFundVoucher $row): string => $row->voucher_date?->format('Y/m/d') ?? '—',
            ],
            'invoice_no' => [
                'label' => __('asset_funds.statement.cols.invoice_no'),
                'width' => '90px',
                'html' => fn (AssetFundVoucher $row): string => '<span style="font-weight:700;color:#082c50">'
                    .e($row->tax_invoice_number ?: '—')
                    .'</span>',
            ],
            'notes' => [
                'label' => __('asset_funds.statement.cols.notes'),
                'width' => '200px',
                'html' => fn (AssetFundVoucher $row): string => '<span style="white-space:normal;word-break:break-word">'
                    .e($row->notes ?: '—')
                    .'</span>',
            ],
        ];
    }

    /**
     * All selectable columns of the withdrawal table, in display order.
     *
     * @return array<string, array{label: string, width?: string, html: callable, total?: callable}>
     */
    public static function withdrawalColumns(): array
    {
        return [
            'serial' => [
                'label' => __('asset_funds.statement.cols.serial'),
                'width' => '30px',
                'html' => fn (AssetFundVoucher $row, int $index): string => (string) ($index + 1),
            ],
            'payee' => [
                'label' => __('asset_funds.statement.cols.payee'),
                'html' => fn (AssetFundVoucher $row): string => '<span style="font-weight:700">'
                    .e($row->party_name ?: '—')
                    .'</span>',
            ],
            'reason' => [
                'label' => __('asset_funds.statement.cols.reason'),
                'html' => fn (AssetFundVoucher $row): string => e($row->expense_reason ?: '—'),
            ],
            'amount_without_tax' => [
                'label' => __('asset_funds.statement.cols.amount_without_tax'),
                'width' => '85px',
                'html' => fn (AssetFundVoucher $row): string => '<span style="font-weight:700">'
                    .($row->amount_without_tax !== null ? number_format((float) $row->amount_without_tax, 2) : '—')
                    .'</span>',
                'total' => fn (array $summary): string => number_format($summary['amount_without_tax'], 2),
            ],
            'tax_amount' => [
                'label' => __('asset_funds.statement.cols.tax_amount_opt'),
                'width' => '70px',
                'html' => fn (AssetFundVoucher $row): string => number_format((float) ($row->tax_amount ?? 0), 2),
                'total' => fn (array $summary): string => number_format($summary['tax_amount'], 2),
            ],
            'gross_amount' => [
                'label' => __('asset_funds.statement.cols.gross_with_tax'),
                'width' => '90px',
                'html' => fn (AssetFundVoucher $row): string => '<span style="font-weight:800;color:#dc2626">'
                    .number_format((float) $row->total_amount, 2)
                    .'</span>',
                'total' => fn (array $summary): string => '<span style="color:#dc2626">'
                    .number_format($summary['total_amount'], 2)
                    .'</span>',
            ],
            'date' => [
                'label' => __('asset_funds.statement.cols.date'),
                'width' => '70px',
                'html' => fn (AssetFundVoucher $row): string => $row->voucher_date?->format('Y/m/d') ?? '—',
            ],
            'voucher_no' => [
                'label' => __('asset_funds.statement.cols.voucher_no'),
                'width' => '80px',
                'html' => fn (AssetFundVoucher $row): string => '<span style="font-weight:700;color:#082c50">'
                    .e((string) $row->voucher_number)
                    .'</span>',
            ],
            'linked_deposit' => [
                'label' => __('asset_funds.statement.cols.linked_deposit'),
                'width' => '90px',
                'html' => fn (AssetFundVoucher $row): string => $row->linkedDepositVoucher
                    ? '<span style="font-weight:700;color:#0284c7">'.e($row->linkedDepositVoucher->voucher_number).'</span>'
                    : '<span style="color:#64748b">'.__('asset_funds.asset_fund_vouchers.disbursement_types.general_short').'</span>',
            ],
            'notes' => [
                'label' => __('asset_funds.statement.cols.notes'),
                'width' => '200px',
                'html' => fn (AssetFundVoucher $row): string => '<span style="white-space:normal;word-break:break-word">'
                    .e($row->notes ?: '—')
                    .'</span>',
            ],
        ];
    }

    /**
     * All selectable summary cards, keyed by summary array key.
     *
     * @return array<string, string>
     */
    public static function summaryCards(): array
    {
        return [
            'total_deposits' => __('asset_funds.statement.summary.total_deposits'),
            'total_withdrawals' => __('asset_funds.statement.summary.total_withdrawals'),
            'total_tax' => __('asset_funds.statement.summary.total_tax'),
            'total_retention' => __('asset_funds.statement.summary.total_retention'),
            'total_fund_share' => __('asset_funds.statement.summary.total_fund_share'),
            'net_balance' => __('asset_funds.statement.summary.net_balance'),
            'gross_balance' => __('asset_funds.statement.summary.gross_balance'),
        ];
    }

    /**
     * Essential identity columns that MUST always appear in the deposit table.
     * These are not toggleable in the customization panel.
     *
     * @return array<string>
     */
    public static function permanentDepositColumns(): array
    {
        return ['serial', 'date', 'invoice_no'];
    }

    /**
     * Essential identity columns that MUST always appear in the withdrawal table.
     * These are not toggleable in the customization panel.
     *
     * @return array<string>
     */
    public static function permanentWithdrawalColumns(): array
    {
        return ['serial', 'payee', 'reason', 'date', 'voucher_no'];
    }

    /**
     * Optional / customizable financial columns for the deposit table.
     *
     * @return array<string, array{label: string, width?: string, html: callable, total?: callable}>
     */
    public static function customizableDepositColumns(): array
    {
        $permanent = self::permanentDepositColumns();

        return array_filter(
            self::depositColumns(),
            fn (string $key): bool => ! in_array($key, $permanent, true),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * Optional / customizable financial columns for the withdrawal table.
     *
     * @return array<string, array{label: string, width?: string, html: callable, total?: callable}>
     */
    public static function customizableWithdrawalColumns(): array
    {
        $permanent = self::permanentWithdrawalColumns();

        return array_filter(
            self::withdrawalColumns(),
            fn (string $key): bool => ! in_array($key, $permanent, true),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * Resolves the full list of deposit columns to display/print:
     * merges permanent identity columns with user-selected optional columns,
     * maintaining the canonical column order.
     *
     * @param  array<string>  $selectedOptional
     * @return array<string>
     */
    public static function resolveActiveDepositColumns(array $selectedOptional, bool $hideTable = false): array
    {
        if ($hideTable) {
            return [];
        }

        $permanent = self::permanentDepositColumns();
        $all = array_keys(self::depositColumns());

        return array_values(array_filter(
            $all,
            fn (string $key): bool => in_array($key, $permanent, true) || in_array($key, $selectedOptional, true),
        ));
    }

    /**
     * Resolves the full list of withdrawal columns to display/print:
     * merges permanent identity columns with user-selected optional columns,
     * maintaining the canonical column order.
     *
     * @param  array<string>  $selectedOptional
     * @return array<string>
     */
    public static function resolveActiveWithdrawalColumns(array $selectedOptional, bool $hideTable = false): array
    {
        if ($hideTable) {
            return [];
        }

        $permanent = self::permanentWithdrawalColumns();
        $all = array_keys(self::withdrawalColumns());

        return array_values(array_filter(
            $all,
            fn (string $key): bool => in_array($key, $permanent, true) || in_array($key, $selectedOptional, true),
        ));
    }

    /**
     * @return array<string, string>
     */
    public static function depositColumnOptions(): array
    {
        return array_map(fn (array $column): string => $column['label'], self::customizableDepositColumns());
    }

    /**
     * @return array<string, string>
     */
    public static function withdrawalColumnOptions(): array
    {
        return array_map(fn (array $column): string => $column['label'], self::customizableWithdrawalColumns());
    }

    /**
     * Keep only the requested keys, in the canonical column order.
     * A null value means "not provided" (defaults to every available column),
     * while an empty string/array means "nothing selected".
     *
     * @param  array<string>  $available
     * @return array<string>
     */
    public static function sanitizeColumns(mixed $requested, array $available): array
    {
        if ($requested === null) {
            return $available;
        }

        if (is_string($requested)) {
            $requested = $requested === '' ? [] : explode(',', $requested);
        }

        if (! is_array($requested)) {
            return $available;
        }

        $requested = array_map('strval', $requested);

        return array_values(array_filter(
            $available,
            fn (string $key): bool => in_array($key, $requested, true),
        ));
    }

    /**
     * Resolves the active summary cards depending on operation filter type:
     * - 'deposit': hides the withdrawals card ('total_withdrawals'); it only appears
     *   in the combined statement (deposit + withdrawal).
     * - 'withdrawal': hides the deposit card ('total_deposits'), the withdrawals card
     *   and the duplicate 'gross_balance' card; keeps tax, retention, fund share and
     *   net_balance (displayed as the total disbursed amount).
     * - 'all': retains selected cards.
     *
     * @param  array<string>|string|null  $requested
     * @return array<string>
     */
    public static function resolveActiveCards(mixed $requested, string $filterType = 'all'): array
    {
        $cards = self::sanitizeColumns($requested, array_keys(self::summaryCards()));

        if ($filterType === 'deposit') {
            $cards = array_filter(
                $cards,
                fn (string $k): bool => $k !== 'total_withdrawals'
            );
        } elseif ($filterType === 'withdrawal') {
            $cards = array_filter(
                $cards,
                fn (string $k): bool => ! in_array($k, [
                    'total_deposits',
                    'total_withdrawals',
                    'gross_balance',
                ], true)
            );
        }

        return array_values($cards);
    }

    /**
     * @return array<string, float>
     */
    public static function depositsSummary(Collection $deposits): array
    {
        return [
            'gross_amount' => (float) $deposits->sum('gross_amount'),
            'tax_amount' => (float) $deposits->sum('tax_amount'),
            'net_after_tax' => (float) $deposits->sum('net_after_tax'),
            'retention_amount' => (float) $deposits->sum('retention_amount'),
            'fund_share_amount' => (float) $deposits->sum('fund_share_amount'),
            'net_after_deductions' => (float) $deposits->sum('total_amount'),
        ];
    }

    /**
     * @return array<string, float>
     */
    public static function withdrawalsSummary(Collection $withdrawals): array
    {
        return [
            'amount_without_tax' => (float) $withdrawals->sum('amount_without_tax'),
            'tax_amount' => (float) $withdrawals->sum('tax_amount'),
            'total_amount' => (float) $withdrawals->sum('total_amount'),
        ];
    }

    /**
     * @return array<string, float>
     */
    public static function summary(Collection $deposits, Collection $withdrawals): array
    {
        $totalDepositsGross = (float) $deposits->sum(function ($row): float {
            $gross = (float) ($row->gross_amount ?? 0);
            if ($gross > 0) {
                return $gross;
            }

            return (float) ($row->total_amount ?? 0)
                + (float) ($row->tax_amount ?? 0)
                + (float) ($row->retention_amount ?? 0)
                + (float) ($row->fund_share_amount ?? 0);
        });

        $totalDepositsNet = (float) $deposits->sum('total_amount');
        $totalWithdrawals = (float) $withdrawals->sum('total_amount');
        $depositsTax = (float) $deposits->sum('tax_amount');
        $depositsRetention = (float) $deposits->sum('retention_amount');
        $depositsFundShare = (float) $deposits->sum('fund_share_amount');
        $netBalance = $totalDepositsNet - $totalWithdrawals;

        // الرصيد / المبلغ المتاح شامل الضرائب والاستقطاعات والنسبة الأخرى
        $grossBalance = $netBalance + $depositsTax + $depositsRetention + $depositsFundShare;

        return [
            'total_deposits' => $totalDepositsGross,
            'total_withdrawals' => $totalWithdrawals,
            'total_tax' => $depositsTax + (float) $withdrawals->sum('tax_amount'),
            'total_retention' => $depositsRetention,
            'total_fund_share' => $depositsFundShare,
            'net_balance' => $netBalance,
            'gross_balance' => $grossBalance,
        ];
    }

    private static function amountWithPercentage(mixed $amount, mixed $percentage): string
    {
        $amount = (float) ($amount ?? 0);

        if ($amount <= 0) {
            return '0';
        }

        $html = number_format($amount, 2);

        if ((float) ($percentage ?? 0) > 0) {
            $html .= ' <small style="color:#64748b">('.((float) $percentage).'%)</small>';
        }

        return $html;
    }
}
