<?php

namespace App\Services\Payroll\Sheet;

use App\Models\CashHandover;
use App\Models\FinancialReceipt;
use App\Models\Payroll\PayrollRecord;
use App\Models\User;
use App\Services\CompanyAuthorizationService;
use App\Services\Financial\CashHandoverService;
use App\Services\Financial\PayrollCollectionReceiptConnector;
use App\Services\Payroll\PayrollCollectionHandoverService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PayrollSheetHandoverService
{
    public static function hasCustody(array $rows, string $month, User $user): bool
    {
        return self::eligibleCustody($rows, $month, $user)['receipts']->isNotEmpty();
    }

    public static function preview(array $rows, string $month, User $user): array
    {
        $state = self::eligibleCustody($rows, $month, $user);
        $receipts = $state['receipts'];
        if ($receipts->isEmpty()) {
            return [];
        }

        $sheet = $state['sheet'];
        $managed = $state['managed'];
        $actorId = $state['actorId'];

        $available = $receipts->mapWithKeys(fn (FinancialReceipt $receipt): array => [
            $receipt->id => max(0, round($receipt->amount - $receipt->reserved - $receipt->delivered, 2)),
        ])->all();
        $groups = PayrollCollectionHandoverService::groupReceipts($receipts, $available, byCompany: true);
        $pendingByGroup = self::pendingHandoversByGroup($groups, $user);
        $result = [];
        foreach ($groups as $key => $group) {
            $first = $group['receipts']->first();
            $company = (int) $first->company_id;
            $result[$key] = [
                'company' => $company,
                'month' => $month,
                'label' => $sheet[$first->source_id]['company_name'].' — '.$group['label'],
                'manager' => $user->isSuperAdmin() || in_array($company, $managed, true),
                'own' => (int) $first->collector_employee_id === (int) $actorId,
                'available' => (int) round($group['total'] * 100),
                'reserved' => (int) round($group['receipts']->sum('reserved') * 100),
                'items' => self::items($group['receipts'], $sheet, $available),
                'pending_handovers' => $pendingByGroup[$key] ?? [],
            ];
        }

        return $result;
    }

    /**
     * Load submitted handovers linked to the previewed receipts in a single query, grouped by custody group key.
     *
     * @param  array<string, array<string, mixed>>  $groups
     * @return array<string, list<array{id: int, number: string, amount: int}>>
     */
    private static function pendingHandoversByGroup(array $groups, User $user): array
    {
        $receiptGroupMap = [];
        foreach ($groups as $groupKey => $group) {
            foreach ($group['receipts'] as $receipt) {
                $receiptGroupMap[(int) $receipt->id] = $groupKey;
            }
        }

        if ($receiptGroupMap === []) {
            return [];
        }

        $query = CashHandover::query()
            ->submitted()
            ->whereHas('items', fn ($q) => $q->whereIn('financial_receipt_id', array_keys($receiptGroupMap)))
            ->with(['items' => fn ($q) => $q->whereIn('financial_receipt_id', array_keys($receiptGroupMap))->select(['id', 'cash_handover_id', 'financial_receipt_id'])])
            ->orderByDesc('id');

        app(CompanyAuthorizationService::class)->scopeForAbility($query, $user, 'view_any_payroll_record');

        $byGroup = [];
        foreach ($query->get(['id', 'handover_number', 'total_requested_amount', 'company_id', 'branch_id', 'requested_by', 'collector_employee_id', 'delivered_by_employee_id']) as $handover) {
            $firstReceiptId = (int) ($handover->items->first()?->financial_receipt_id ?? 0);
            $groupKey = $receiptGroupMap[$firstReceiptId] ?? null;
            if ($groupKey === null) {
                continue;
            }

            $byGroup[$groupKey][] = [
                'id' => (int) $handover->id,
                'number' => (string) $handover->handover_number,
                'amount' => (int) round((float) $handover->total_requested_amount * 100),
            ];
        }

        return $byGroup;
    }

    /**
     * @return array{sheet: Collection, receipts: Collection, managed: list<int>, actorId: ?int}
     */
    private static function eligibleCustody(array $rows, string $month, User $user): array
    {
        $sheet = collect($rows)->where('operation_type', 'collection')->whereNotNull('existing_id')->keyBy('existing_id');
        if ($sheet->isEmpty()) {
            return ['sheet' => $sheet, 'receipts' => collect(), 'managed' => [], 'actorId' => null];
        }

        $auth = app(CompanyAuthorizationService::class);
        $actorId = PayrollCollectionReceiptConnector::resolveActiveCollectorEmployee($user)?->id;
        $managed = array_map('intval', $auth->managedCompanyIds($user, fresh: true));
        $records = PayrollRecord::query()->whereKey($sheet->keys()->all())
            ->where('operation_type', 'collection')->whereDate('payroll_month', $month.'-01');
        $auth->scopeForAbility($records, $user, 'view_any_payroll_record');
        $auth->scopeForAbility($records, $user, 'request_cash_handover');
        $records = $records->get()->filter(function (PayrollRecord $record) use ($sheet): bool {
            $row = $sheet[$record->id];

            return $record->isManaged() && (int) $record->employee_id === (int) $row['employee_id']
                && (int) $record->company_id === (int) $row['company_id'];
        })->keyBy('id');

        if ($records->isEmpty()) {
            return ['sheet' => $sheet, 'receipts' => collect(), 'managed' => $managed, 'actorId' => $actorId];
        }

        return [
            'sheet' => $sheet,
            'receipts' => self::custody($records, $user, $managed, $actorId),
            'managed' => $managed,
            'actorId' => $actorId,
        ];
    }

    private static function custody(Collection $records, User $user, array $managed, ?int $actorId): Collection
    {
        $query = FinancialReceipt::query()->confirmed()->cash()
            ->where('source_type', FinancialReceipt::SOURCE_PAYROLL_COLLECTION)
            ->whereIn('source_id', $records->keys())->where('collector_employee_id', '>', 0)
            ->where(fn ($q) => $q->whereNull('branch_id')->orWhereHas('branch', fn ($branch) =>
                $branch->whereColumn('branches.company_id', 'financial_receipts.company_id')))
            ->withSum('reservedHandoverItems as reserved', 'requested_amount')
            ->withSum('confirmedHandoverItems as delivered', 'confirmed_amount')
            ->orderBy('id');

        app(CompanyAuthorizationService::class)->scopeForAbility($query, $user, 'request_cash_handover');
        if (! $user->isSuperAdmin()) {
            $query->where(fn ($q) => $q->whereIn('company_id', $managed)->orWhere('collector_employee_id', $actorId ?? 0));
        }

        return $query->get()->filter(fn (FinancialReceipt $receipt): bool =>
            (int) $receipt->company_id === (int) $records[$receipt->source_id]->company_id
            && ! $receipt->isAllocatedTreasuryCash() && (float) $receipt->amount > (float) $receipt->delivered);
    }

    private static function items(Collection $receipts, Collection $sheet, array $available): array
    {
        $items = [];
        foreach ($receipts as $receipt) {
            $row = $sheet[$receipt->source_id];
            $items[$receipt->id] = [
                'record' => (int) $receipt->source_id,
                'employee' => (int) $row['employee_id'],
                'name' => $row['name'],
                'number' => $receipt->receipt_number,
                'available' => (int) round($available[$receipt->id] * 100),
                'reserved' => (int) round($receipt->reserved * 100),
            ];
        }

        return $items;
    }

    public static function submit(array $preview, string $groupKey, array $amounts, ?int $deliverer, User $user): CashHandover
    {
        $group = $preview['groups'][$groupKey] ?? null;
        if (! $group || ! $amounts || $preview['user'] !== (int) $user->id) {
            self::stale();
        }
        if (! $group['own'] && ! $deliverer) {
            throw ValidationException::withMessages(['deliverer' => __('financial.errors.payroll_handover_deliverer_required')]);
        }

        $items = [];
        foreach ($amounts as $id => $amount) {
            if (! isset($group['items'][$id]) || ! is_string($amount) || ! preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D', $amount)
                || (float) $amount <= 0 || round((float) $amount * 100) > $group['items'][$id]['available']) {
                throw ValidationException::withMessages(['items' => __('finance.payroll_records.sheet.custody_amount_error')]);
            }
            $items[$id] = (float) $amount;
        }
        ksort($items);

        return DB::transaction(function () use ($preview, $group, $groupKey, $items, $deliverer, $user): CashHandover {
            DB::table('companies')->where('id', $group['company'])->lockForUpdate()->firstOrFail();
            $existing = CashHandover::where('request_key', $preview['key'])->lockForUpdate()->first();
            $selected = array_intersect_key($group['items'], $items);
            self::checkLockedItems($groupKey, $group, $selected, $user, $existing !== null);

            return CashHandoverService::request($items, [
                'request_key' => $preview['key'],
                'delivered_by_employee_id' => $deliverer,
            ], $user);
        });
    }

    private static function checkLockedItems(string $key, array $group, array $selected, User $user, bool $replay): void
    {
        $records = PayrollRecord::whereIn('id', array_column($selected, 'record'))
            ->where('company_id', $group['company'])->whereDate('payroll_month', $group['month'].'-01')
            ->where('operation_type', 'collection')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $receipts = FinancialReceipt::whereIn('id', array_keys($selected))
            ->where('source_type', FinancialReceipt::SOURCE_PAYROLL_COLLECTION)
            ->confirmed()->cash()->orderBy('id')->lockForUpdate()->get();

        if ($receipts->count() !== count($selected)) {
            self::stale();
        }

        $availableByReceipt = $replay ? [] : CashHandoverService::availableAmountsForLockedReceipts($receipts);

        $auth = app(CompanyAuthorizationService::class);
        foreach ($records as $record) {
            $auth->authorize($user, 'view_any_payroll_record', $record);
            $auth->authorize($user, 'request_cash_handover', $record);
        }
        foreach ($receipts as $receipt) {
            $expected = $selected[$receipt->id];
            $record = $records->get($receipt->source_id);
            if (! $record?->isManaged() || (int) $record->employee_id !== $expected['employee']
                || (int) $receipt->company_id !== $group['company']
                || (int) $receipt->source_id !== $expected['record']
                || $key !== PayrollCollectionHandoverService::groupKey($receipt, byCompany: true)
                || $receipt->receipt_number !== $expected['number'] || $receipt->isAllocatedTreasuryCash()) {
                self::stale();
            }

            if (! $replay && (int) round(($availableByReceipt[(int) $receipt->id] ?? 0.0) * 100) !== $expected['available']) {
                self::stale();
            }
        }
    }

    private static function stale(): never
    {
        throw ValidationException::withMessages(['items' => __('finance.payroll_records.sheet.custody_changed')]);
    }
}
