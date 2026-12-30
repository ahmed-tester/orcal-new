<?php

namespace App\Services\Payroll\Deletion;

use App\Models\CashHandover;
use App\Models\CashHandoverItem;
use App\Models\Company;
use App\Models\FinancialReceipt;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\Payroll\FinancialApprovalRequestItem;
use App\Models\Payroll\PayrollPayment;
use App\Models\Payroll\PayrollRecord;
use App\Models\TreasuryTransaction;
use App\Models\UnifiedSuspenseAmount;
use Illuminate\Support\Collection;

class DeletionFingerprintBuilder
{
    /**
     * Build a deterministic SHA-256 fingerprint covering every selected record,
     * counterpart record, payment, approval request/item, receipt, handover/item,
     * suspense row, installment link, ledger movement, and displayed company balance.
     *
     * @param  Collection<int, PayrollRecord>  $selectedRecords
     * @param  array<string, mixed>  $deps
     * @param  array<int, array<string, mixed>>  $companyImpacts
     */
    public static function buildFingerprint(Collection $selectedRecords, array $deps, array $companyImpacts): string
    {
        $mapRecord = static fn (PayrollRecord $r): array => [
            'id' => (int) $r->id,
            'record_number' => (string) ($r->record_number ?? ''),
            'operation_type' => (string) $r->operation_type,
            'company_id' => (int) $r->company_id,
            'employee_id' => (int) $r->employee_id,
            'payroll_month' => $r->payroll_month?->toDateString(),
            'basic_salary_halalas' => DeletionAmounts::toHalalas($r->basic_salary),
            'additional_halalas' => DeletionAmounts::toHalalas($r->additional_amount),
            'deduction_halalas' => DeletionAmounts::toHalalas($r->deduction_amount),
            'notes' => $r->notes,
            'net_halalas' => DeletionAmounts::toHalalas($r->net_amount),
            'paid_halalas' => DeletionAmounts::toHalalas($r->paid_amount),
            'remaining_halalas' => DeletionAmounts::toHalalas($r->remaining_amount),
            'payment_status' => $r->payment_status?->value,
            'metadata' => self::canonicalize($r->metadata ?? []),
            'updated_at' => $r->updated_at?->toIso8601String(),
        ];

        $mapApprovalItem = static fn (FinancialApprovalRequestItem $item): array => [
            'id' => (int) $item->id,
            'request_id' => (int) $item->request_id,
            'version' => (int) $item->version,
            'payroll_record_id' => $item->payroll_record_id ? (int) $item->payroll_record_id : null,
            'company_id' => (int) $item->company_id,
            'employee_id' => (int) $item->employee_id,
            'branch_id' => $item->branch_id !== null ? (int) $item->branch_id : null,
            'status' => $item->status?->value,
            'requested_halalas' => DeletionAmounts::toHalalas($item->requested_amount),
            'payment_method' => (string) $item->payment_method,
            'idempotency_key' => (string) $item->idempotency_key,
            'payroll_payment_id' => $item->payroll_payment_id ? (int) $item->payroll_payment_id : null,
            'proof_path' => $item->proof_path,
            'updated_at' => $item->updated_at?->toIso8601String(),
        ];

        $payload = [
            'selected_ids' => $selectedRecords->keys()->map(fn ($id): int => (int) $id)->sort()->values()->all(),
            'counterpart_ids' => $deps['counterparts']->keys()->map(fn ($id): int => (int) $id)->sort()->values()->all(),
            'selected_records' => $selectedRecords->sortBy('id')->map($mapRecord)->values()->all(),
            'counterpart_records' => $deps['counterparts']->sortBy('id')->map($mapRecord)->values()->all(),
            'payments' => $deps['payments']->sortBy('id')->map(fn (PayrollPayment $p): array => [
                'id' => (int) $p->id,
                'payment_number' => (string) ($p->payment_number ?? ''),
                'payroll_record_id' => (int) $p->payroll_record_id,
                'company_id' => (int) $p->company_id,
                'employee_id' => (int) $p->employee_id,
                'payment_method' => (string) $p->payment_method,
                'amount_halalas' => DeletionAmounts::toHalalas($p->amount),
                'treasury_transaction_id' => $p->treasury_transaction_id ? (int) $p->treasury_transaction_id : null,
                'metadata' => self::canonicalize($p->metadata ?? []),
                'updated_at' => $p->updated_at?->toIso8601String(),
            ])->values()->all(),
            'approval_requests' => $deps['approval_requests']->sortBy('id')->map(fn (FinancialApprovalRequest $req): array => [
                'id' => (int) $req->id,
                'request_number' => (string) ($req->request_number ?? ''),
                'status' => $req->status?->value,
                'version' => (int) $req->version,
                'updated_at' => $req->updated_at?->toIso8601String(),
            ])->values()->all(),
            'approval_items' => $deps['approval_items']->sortBy('id')->map($mapApprovalItem)->values()->all(),
            'external_approval_items' => collect($deps['external_approval_items_by_payment_id'])
                ->collapse()->sortBy('id')->map($mapApprovalItem)->values()->all(),
            'receipts' => $deps['receipts']->sortBy('id')->map(fn (FinancialReceipt $r): array => [
                'id' => (int) $r->id,
                'receipt_number' => (string) ($r->receipt_number ?? ''),
                'source_id' => (int) $r->source_id,
                'company_id' => (int) $r->company_id,
                'branch_id' => $r->branch_id !== null ? (int) $r->branch_id : null,
                'status' => $r->status?->value,
                'payment_method' => $r->payment_method?->value,
                'amount_halalas' => DeletionAmounts::toHalalas($r->amount),
                'refunded_halalas' => DeletionAmounts::toHalalas($r->refundedAmount()),
                'proof_path' => $r->proof_path,
                'metadata' => self::canonicalize($r->metadata ?? []),
                'updated_at' => $r->updated_at?->toIso8601String(),
            ])->values()->all(),
            'handovers' => $deps['handovers']->sortBy('id')->map(fn (CashHandover $h): array => [
                'id' => (int) $h->id,
                'handover_number' => (string) ($h->handover_number ?? ''),
                'company_id' => (int) $h->company_id,
                'branch_id' => $h->branch_id !== null ? (int) $h->branch_id : null,
                'status' => $h->status?->value,
                'requested_halalas' => DeletionAmounts::toHalalas($h->total_requested_amount),
                'confirmed_halalas' => DeletionAmounts::toHalalas($h->total_confirmed_amount),
                'treasury_transaction_id' => $h->treasury_transaction_id ? (int) $h->treasury_transaction_id : null,
                'metadata' => self::canonicalize($h->metadata ?? []),
                'updated_at' => $h->updated_at?->toIso8601String(),
                'items' => $h->items->sortBy('id')->map(fn (CashHandoverItem $hi): array => [
                    'id' => (int) $hi->id,
                    'company_id' => (int) $hi->company_id,
                    'financial_receipt_id' => (int) $hi->financial_receipt_id,
                    'requested_halalas' => DeletionAmounts::toHalalas($hi->requested_amount),
                    'confirmed_halalas' => DeletionAmounts::toHalalas($hi->confirmed_amount),
                    'confirmed_at' => $hi->getRawOriginal('confirmed_at'),
                    'metadata' => self::canonicalize($hi->metadata ?? []),
                    'updated_at' => $hi->updated_at?->toIso8601String(),
                ])->values()->all(),
            ])->values()->all(),
            'suspense_amounts' => $deps['suspense_amounts']->sortBy('id')->map(fn (UnifiedSuspenseAmount $s): array => [
                'id' => (int) $s->id,
                'company_id' => (int) $s->company_id,
                'amount_halalas' => DeletionAmounts::toHalalas($s->amount),
                'status' => (string) $s->status,
                'updated_at' => $s->updated_at?->toIso8601String(),
            ])->values()->all(),
            'installment_payment_ids' => $deps['installment_payments']->pluck('id')->map(fn ($id): int => (int) $id)->sort()->values()->all(),
            'treasury_transactions' => $deps['treasury_transactions']->sortBy('id')->map(fn (TreasuryTransaction $tx): array => [
                'id' => (int) $tx->id,
                'company_id' => (int) $tx->company_id,
                'type' => $tx->transaction_type?->value,
                'amount_halalas' => DeletionAmounts::toHalalas($tx->amount),
                'balance_after_halalas' => DeletionAmounts::toHalalas($tx->balance_after),
                'metadata' => self::canonicalize($tx->metadata ?? []),
            ])->values()->all(),
            'company_balances' => collect($companyImpacts)->sortBy('company_id')->map(fn (array $impact): array => [
                'company_id' => (int) $impact['company_id'],
                'balance_before_halalas' => (int) $impact['balance_before_halalas'],
                'incoming_halalas' => (int) $impact['incoming_halalas'],
                'outgoing_halalas' => (int) $impact['outgoing_halalas'],
                'balance_after_halalas' => (int) $impact['balance_after_halalas'],
            ])->values()->all(),
        ];

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private static function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        foreach ($value as $k => $v) {
            $value[$k] = self::canonicalize($v);
        }

        return $value;
    }
}
