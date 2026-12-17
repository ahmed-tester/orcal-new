<?php

namespace App\Services\Performance;

use App\Models\Branch;
use App\Models\Company;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class InstallmentCollectionDiagnostics
{
    public const GROUPS = ['older', 'current', 'later', 'undated', 'before', 'after', 'excluded'];

    public function report(array $filters): array
    {
        abort_unless(auth()->user()?->status === 'active' && auth()->user()->isSuperAdmin(), 403);

        return DB::transaction(function () use ($filters) {
            $ids = CompanyDepartmentPerformanceService::getAuthorizedCompanyIds();
            $contracts = CompanySummaryOverviewService::installmentStatement($filters, $ids, 'amount')->reorder()->toBase();
            $payments = CompanySummaryOverviewService::installmentStatement($filters, $ids, 'collected')->reorder()->toBase();
            $rows = $this->voucherRows($contracts, $payments, $filters);
            $balances = $this->balances($contracts);
            $summary = $this->summary(clone $rows, clone $balances);

            return [
                'filters' => $filters,
                'companies' => Company::whereIn('id', $ids)->orderBy('trade_name')->pluck('trade_name', 'id'),
                'branches' => Branch::whereIn('company_id', $ids)->orderBy('name')->get(['id', 'company_id', 'name']),
                'summary' => $summary,
                'vouchers' => $rows->when($filters['group'] ?? null, fn ($q, $group) => $q->where('bucket', $group))
                    ->orderByDesc('payment_date')->orderByDesc('id')->simplePaginate(40, ['*'], 'vouchers')->appends($filters),
                'contracts' => $balances->orderByDesc('mismatch')->orderByDesc('id')
                    ->simplePaginate(40, ['*'], 'contracts')->appends($filters),
            ];
        });
    }

    private function voucherRows(Builder $contracts, Builder $payments, array $filters): Builder
    {
        $columns = ['p.id', 'p.voucher_number', 'p.payment_date', 'p.amount', 'p.installment_id', 'i.installment_number', 'i.installment_date'];
        $dates = [$filters['date_from'], $filters['date_to']];
        $included = DB::query()->fromSub(clone $payments, 'p')
            ->join('installments as i', 'i.id', '=', 'p.installment_id')->select($columns)
            ->selectRaw("CASE WHEN i.installment_date < ? THEN 'older' WHEN i.installment_date > ? THEN 'later'
                WHEN i.installment_date IS NULL THEN 'undated' ELSE 'current' END AS bucket", $dates);

        // Contract balances include all linked payments, even outside the dashboard payment scope.
        $outside = DB::table('installment_payments as p')
            ->joinSub(clone $contracts, 'i', 'i.id', '=', 'p.installment_id')
            ->whereNotIn('p.id', (clone $payments)->select('id'))->select($columns)
            ->selectRaw("CASE WHEN p.payment_date < ? THEN 'before' WHEN p.payment_date > ? THEN 'after'
                ELSE 'excluded' END AS bucket", $dates);

        return DB::query()->fromSub($included->unionAll($outside), 'vouchers');
    }

    private function balances(Builder $contracts): Builder
    {
        $linked = DB::table('installment_payments')
            ->whereIn('installment_id', (clone $contracts)->select('id'))
            ->selectRaw('installment_id, SUM(amount) AS linked')->groupBy('installment_id');
        $rows = DB::query()->fromSub($contracts, 'i')
            ->leftJoinSub($linked, 'p', 'p.installment_id', '=', 'i.id')
            ->selectRaw('i.id, i.installment_number, i.installment_date, i.total_amount,
                COALESCE(i.down_payment, 0) AS down_payment, COALESCE(i.paid_amount, 0) AS paid_amount,
                COALESCE(i.remaining_amount, 0) AS remaining_amount, COALESCE(p.linked, 0) AS linked,
                ROUND(i.total_amount - COALESCE(i.down_payment, 0) - COALESCE(p.linked, 0), 2) AS raw_balance');
        $expected = DB::query()->fromSub($rows, 'balances')->selectRaw('balances.*,
            CASE WHEN raw_balance > 0 THEN raw_balance ELSE 0 END AS expected,
            CASE WHEN raw_balance < 0 THEN -raw_balance ELSE 0 END AS excess');

        return DB::query()->fromSub(DB::query()->fromSub($expected, 'checked_balances')
            ->selectRaw('checked_balances.*, ROUND(remaining_amount - expected, 2) AS drift,
                CASE WHEN ROUND(paid_amount - linked, 2) <> 0 OR ROUND(remaining_amount - expected, 2) <> 0
                    THEN 1 ELSE 0 END AS mismatch'), 'reconciliation');
    }

    private function summary(Builder $rows, Builder $balances): array
    {
        $groups = $rows->selectRaw('bucket, SUM(amount) AS amount')->groupBy('bucket')->pluck('amount', 'bucket');
        $totals = $balances->selectRaw('SUM(total_amount) AS total, SUM(down_payment) AS deposit,
            SUM(remaining_amount) AS remaining, SUM(linked) AS linked, SUM(excess) AS excess,
            SUM(drift) AS drift, SUM(mismatch) AS mismatches')->first();
        $s = [];
        foreach (self::GROUPS as $key) {
            $s[$key] = (int) round(100 * ($groups[$key] ?? 0));
        }
        foreach (['total', 'deposit', 'remaining', 'linked', 'excess', 'drift'] as $key) {
            $s[$key] = (int) round(100 * ($totals->$key ?? 0));
        }
        $s['mismatches'] = (int) $totals->mismatches;
        $s['collected'] = $s['current'] + $s['older'] + $s['later'] + $s['undated'];
        $s['gap'] = $s['collected'] - ($s['total'] - $s['remaining']);
        $s['unexplained'] = $s['gap'] - ($s['older'] + $s['later'] + $s['undated']
            - $s['before'] - $s['after'] - $s['excluded'] - $s['deposit'] + $s['excess']);

        return $s;
    }
}
