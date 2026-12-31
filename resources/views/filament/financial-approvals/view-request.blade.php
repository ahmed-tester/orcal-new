<x-filament-panels::page>
    @php
        $request = $this->getApprovalRecord();
        $isPayroll = $request->isPayroll();
        $isViolation = $request->isViolationTransaction();
        $isInstallment = $request->isInstallment();
        $violationPayload = $this->violationPayload;
        $installmentPayload = $this->installmentPayload;
        $installmentReceipt = $this->installmentReceipt;
        $installmentBalanceSummary = $this->installmentBalanceSummary;
        $overall = $this->overallTotals;
        $filtered = $this->filteredTotals;
        $items = $isPayroll ? $this->paginatedItems : null;
        $summaries = $this->companySummaries;
        $deductionSummaries = $isPayroll ? $this->payrollDeductionSummaries : [];
        $payrollBreakdown = $isPayroll ? $this->payrollOverallBreakdown : null;
        $selectedDeduction = $isPayroll ? $this->selectedDeductionItemDetails : null;
        $currency = __('services_tracking.currency_sar');

        $methodLabels = [
            'cash' => __('financial.payment_methods.cash'),
            'bank' => __('financial.payment_methods.bank_transfer'),
            'bank_transfer' => __('financial.payment_methods.bank_transfer'),
        ];
    @endphp

    <div style="display: flex; flex-direction: column; gap: 1.25rem; font-size: 0.875rem; color: #0f172a;" class="dark:text-gray-100">
        {{-- 1. Request Summary Card --}}
        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(175px, 1fr)); gap: 0.85rem; padding: 1.1rem 1.25rem; border-radius: 0.85rem; background: #ffffff; border: 1px solid #e2e8f0; box-shadow: 0 1px 2px rgba(0,0,0,0.04);" class="dark:bg-gray-900 dark:border-gray-700">
            <div>
                <div style="font-size: 0.72rem; color: #64748b; margin-bottom: 0.2rem;">{{ __('financial.approval.columns.request_number') }}</div>
                <div style="font-weight: 800; font-family: monospace; font-size: 0.95rem;">{{ $request->request_number }}</div>
            </div>
            <div>
                <div style="font-size: 0.72rem; color: #64748b; margin-bottom: 0.2rem;">{{ __('financial.approval.columns.source_type') }}</div>
                <div style="font-weight: 700;">{{ \App\Services\Financial\Approvals\ApprovalWorkflowService::sourceLabel($request) }}</div>
            </div>
            <div>
                <div style="font-size: 0.72rem; color: #64748b; margin-bottom: 0.2rem;">{{ __('financial.approval.columns.status') }}</div>
                <div>
                    <span style="display: inline-block; padding: 0.2rem 0.65rem; border-radius: 9999px; font-size: 0.75rem; font-weight: 700; background: #fef3c7; color: #92400e; border: 1px solid #fde68a;">
                        {{ \App\Services\Financial\Approvals\ApprovalWorkflowService::statusLabel($request) }}
                    </span>
                </div>
            </div>
            @if($isPayroll)
                <div>
                    <div style="font-size: 0.72rem; color: #64748b; margin-bottom: 0.2rem;">{{ __('financial.approval.columns.payroll_month') }}</div>
                    <div style="font-weight: 700;">{{ $request->payroll_month ?? '-' }}</div>
                </div>
                <div>
                    <div style="font-size: 0.72rem; color: #64748b; margin-bottom: 0.2rem;">{{ __('financial.approval.columns.employees_count') }}</div>
                    <div style="font-weight: 800; color: #0369a1; font-size: 1rem;">{{ $overall['count'] }}</div>
                </div>
            @endif
            <div>
                <div style="font-size: 0.72rem; color: #64748b; margin-bottom: 0.2rem;">{{ __('financial.approval.columns.total_amount') }}</div>
                <div style="font-weight: 800; color: #15803d; font-size: 1rem; font-variant-numeric: tabular-nums;">{{ number_format($overall['requested'], 2) }}</div>
            </div>
            <div>
                <div style="font-size: 0.72rem; color: #64748b; margin-bottom: 0.2rem;">{{ __('financial.approval.columns.submitter') }}</div>
                <div style="font-weight: 600;">{{ $request->submitter?->name ?? '-' }}</div>
            </div>
            <div>
                <div style="font-size: 0.72rem; color: #64748b; margin-bottom: 0.2rem;">{{ \App\Services\Financial\Approvals\ApprovalWorkflowService::firstStageReviewerColumnLabel($request) }}</div>
                <div style="font-weight: 600;">{{ $request->treasuryReviewer?->name ?? '-' }}</div>
            </div>
            <div>
                <div style="font-size: 0.72rem; color: #64748b; margin-bottom: 0.2rem;">{{ __('financial.approval.columns.manager') }}</div>
                <div style="font-weight: 600;">{{ $request->managerUser?->name ?? '-' }}</div>
            </div>
            @if($isViolation && $request->violationTransaction)
                <div>
                    <div style="font-size: 0.72rem; color: #64748b; margin-bottom: 0.2rem;">{{ __('violations.transactions.fields.voucher_number') }}</div>
                    <div style="font-weight: 800; font-family: monospace; color: #1d4ed8;">{{ $request->violationTransaction->voucher_number }}</div>
                </div>
            @endif
            @if($isInstallment && $request->disbursedInstallment)
                <div>
                    <div style="font-size: 0.72rem; color: #64748b; margin-bottom: 0.2rem;">{{ __('finance.installments.fields.installment_number') }}</div>
                    <div style="font-weight: 800; font-family: monospace; color: #1d4ed8;">{{ $request->disbursedInstallment->installment_number }}</div>
                </div>
            @endif
            @if($isInstallment && $request->installmentPayment)
                <div>
                    <div style="font-size: 0.72rem; color: #64748b; margin-bottom: 0.2rem;">{{ __('finance.installment_payments.fields.voucher_number') }}</div>
                    <div style="font-weight: 800; font-family: monospace; color: #15803d;">{{ $request->installmentPayment->voucher_number }}</div>
                </div>
            @endif
            <div style="grid-column: 1 / -1; padding-top: 0.5rem; border-top: 1px dashed #cbd5e1;">
                <span style="font-size: 0.75rem; color: #64748b;">{{ __('financial.approval.columns.companies') }}:</span>
                <span style="font-weight: 700;">{{ $request->companies->pluck('trade_name')->join('، ') ?: '-' }}</span>
            </div>
        </div>

        @if($request->last_error)
            <div style="padding: 0.85rem 1.1rem; border-radius: 0.75rem; background: #fef2f2; border: 1px solid #fecaca; color: #b91c1c; font-size: 0.82rem;">
                <strong>{{ __('financial.approval.fields.last_error') }}:</strong> {{ $request->last_error }}
            </div>
        @endif

        @if($isPayroll && $payrollBreakdown)
            {{-- 1.b Payroll Financial Breakdown Cards --}}
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 0.85rem;">
                <div style="padding: 0.95rem 1.15rem; border-radius: 0.85rem; background: #eff6ff; border: 1px solid #bfdbfe;" class="dark:bg-blue-950/30 dark:border-blue-800/50">
                    <div style="font-size: 0.75rem; font-weight: 600; color: #1e40af; margin-bottom: 0.25rem;" class="dark:text-blue-300">
                        {{ __('financial.approval.deductions.card_entitlements') }}
                    </div>
                    <div style="font-size: 1.2rem; font-weight: 800; color: #1e3a8a; font-variant-numeric: tabular-nums;" class="dark:text-blue-100">
                        {{ number_format($payrollBreakdown['entitlements'], 2) }} <span style="font-size: 0.78rem; font-weight: 600;">{{ $currency }}</span>
                    </div>
                </div>

                <div style="padding: 0.95rem 1.15rem; border-radius: 0.85rem; background: #fffbeb; border: 1px solid #fde68a;" class="dark:bg-amber-950/30 dark:border-amber-800/50">
                    <div style="font-size: 0.75rem; font-weight: 600; color: #b45309; margin-bottom: 0.25rem;" class="dark:text-amber-300">
                        {{ __('financial.approval.deductions.card_deductions') }}
                    </div>
                    <div style="font-size: 1.2rem; font-weight: 800; color: #92400e; font-variant-numeric: tabular-nums;" class="dark:text-amber-100">
                        {{ number_format($payrollBreakdown['deductions'], 2) }} <span style="font-size: 0.78rem; font-weight: 600;">{{ $currency }}</span>
                    </div>
                </div>

                <div style="padding: 0.95rem 1.15rem; border-radius: 0.85rem; background: #f0fdf4; border: 1px solid #bbf7d0;" class="dark:bg-emerald-950/30 dark:border-emerald-800/50">
                    <div style="font-size: 0.75rem; font-weight: 600; color: #15803d; margin-bottom: 0.25rem;" class="dark:text-emerald-300">
                        {{ __('financial.approval.deductions.card_treasury_requested') }}
                    </div>
                    <div style="font-size: 1.2rem; font-weight: 800; color: #166534; font-variant-numeric: tabular-nums;" class="dark:text-emerald-100">
                        {{ number_format($payrollBreakdown['requested'], 2) }} <span style="font-size: 0.78rem; font-weight: 600;">{{ $currency }}</span>
                    </div>
                </div>
            </div>
        @endif

        @if($isPayroll && ($treasuryRows = $this->payrollTreasuryPreview) !== [])
            <div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900">
                <h3 class="mb-3 text-base font-semibold">{{ __('financial.payroll_treasury.heading') }}</h3>
                @include('filament.financial-approvals.partials.payroll-treasury-preview', ['rows' => $treasuryRows])
            </div>
        @endif

        @if($isInstallment && $installmentPayload)
            {{-- Installment Advance / Repayment Request Details --}}
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 0.85rem; padding: 1.1rem 1.25rem; border-radius: 0.85rem; background: #ffffff; border: 1px solid #e2e8f0;" class="dark:bg-gray-900 dark:border-gray-700">
                <div>
                    <div style="font-size: 0.72rem; color: #64748b; margin-bottom: 0.2rem;">{{ __('finance.installments.approval.fields.operation_type') }}</div>
                    <div style="font-weight: 700;">{{ __('finance.installments.approval.operations.' . $installmentPayload->operationType) }}</div>
                </div>
                <div>
                    <div style="font-size: 0.72rem; color: #64748b; margin-bottom: 0.2rem;">{{ __('finance.installments.fields.beneficiary') }}</div>
                    <div style="font-weight: 700;">{{ $installmentPayload->beneficiaryName }}</div>
                </div>
                <div>
                    <div style="font-size: 0.72rem; color: #64748b; margin-bottom: 0.2rem;">{{ __('financial.approval.item_columns.method') }}</div>
                    <div style="font-weight: 700;">{{ $methodLabels[$installmentPayload->paymentMethod] ?? $installmentPayload->paymentMethod }}</div>
                </div>
                <div>
                    <div style="font-size: 0.72rem; color: #64748b; margin-bottom: 0.2rem;">{{ __('finance.installments.fields.installment_date') }}</div>
                    <div style="font-weight: 700; font-family: monospace;">{{ $installmentPayload->transactionDate }}</div>
                </div>
                @if($request->installment)
                    <div>
                        <div style="font-size: 0.72rem; color: #64748b; margin-bottom: 0.2rem;">{{ __('finance.installments.fields.installment_number') }}</div>
                        <div style="font-weight: 700; font-family: monospace;">{{ $request->installment->installment_number }}</div>
                    </div>
                @endif
                @if($request->installmentSchedule)
                    <div>
                        <div style="font-size: 0.72rem; color: #64748b; margin-bottom: 0.2rem;">{{ __('finance.installments.approval.fields.schedule') }}</div>
                        <div style="font-weight: 700;">#{{ $request->installmentSchedule->installment_order }} ({{ $request->installmentSchedule->due_date?->format('Y-m-d') }})</div>
                    </div>
                @endif
                @if($installmentPayload->isAdvanceDisbursement())
                    <div>
                        <div style="font-size: 0.72rem; color: #64748b; margin-bottom: 0.2rem;">{{ __('finance.installments.fields.months_count') }}</div>
                        <div style="font-weight: 700;">{{ $installmentPayload->details['months_count'] ?? 1 }}</div>
                    </div>
                @endif
                @if($installmentBalanceSummary)
                    <div>
                        <div style="font-size: 0.72rem; color: #64748b; margin-bottom: 0.2rem;">{{ __('finance.installments.fields.remaining_amount') }}</div>
                        <div style="font-weight: 700; font-variant-numeric: tabular-nums;">{{ number_format($installmentBalanceSummary['remaining'], 2) }}</div>
                    </div>
                    <div>
                        <div style="font-size: 0.72rem; color: #64748b; margin-bottom: 0.2rem;">{{ __('finance.installments.approval.fields.reserved_amount') }}</div>
                        <div style="font-weight: 700; color: #b45309; font-variant-numeric: tabular-nums;">{{ number_format($installmentBalanceSummary['reserved'], 2) }}</div>
                    </div>
                @endif
                @if(! empty($installmentPayload->details['reference_number']))
                    <div>
                        <div style="font-size: 0.72rem; color: #64748b; margin-bottom: 0.2rem;">{{ __('financial.fields.reference_number') }}</div>
                        <div style="font-weight: 700; font-family: monospace;">{{ $installmentPayload->details['reference_number'] }}</div>
                    </div>
                @endif
                @if(! empty($installmentPayload->details['destination_reference']))
                    <div>
                        <div style="font-size: 0.72rem; color: #64748b; margin-bottom: 0.2rem;">{{ __('financial.fields.destination_reference') }}</div>
                        <div style="font-weight: 700; font-family: monospace;">{{ $installmentPayload->details['destination_reference'] }}</div>
                    </div>
                @endif
                @if(! empty($installmentPayload->details['proof_path']) || ! empty($installmentReceipt?->proof_path))
                    <div>
                        <div style="font-size: 0.72rem; color: #64748b; margin-bottom: 0.2rem;">{{ __('financial.fields.proof') }}</div>
                        <div style="display: flex; gap: 0.5rem; flex-wrap: wrap;">
                            <a href="{{ route('financial-approvals.proof', ['financialApprovalRequest' => $request, 'kind' => 'request']) }}" target="_blank" rel="noopener noreferrer" style="color: #1d4ed8; font-weight: 700; text-decoration: underline;">
                                {{ __('finance.installments.approval.actions.view_proof') }}
                            </a>
                            <a href="{{ route('financial-approvals.proof', ['financialApprovalRequest' => $request, 'kind' => 'request', 'download' => 1]) }}" style="color: #475569; font-weight: 600; text-decoration: underline;">
                                {{ __('finance.installments.approval.actions.download_proof') }}
                            </a>
                        </div>
                    </div>
                @endif
                <div style="grid-column: 1 / -1;">
                    <div style="font-size: 0.72rem; color: #64748b; margin-bottom: 0.2rem;">{{ __('finance.installments.fields.description') }}</div>
                    <div style="font-weight: 600;">{{ $installmentPayload->description ?: '-' }}</div>
                </div>
            </div>

                @if($installmentPayload->isDirectCash())
                    @php
                        $cash = $request->metadata['direct_cash'] ?? [];
                    @endphp
                    <section style="margin-top:1rem;padding:1rem;border:1px solid #94a3b8;border-radius:.75rem">
                        <strong>{{ __('direct_cash.'.($cash['state'] ?? 'waiting')) }}</strong>
                        <div>{{ __('direct_cash.payer') }} — {{ $installmentPayload->details['payer_name'] }}</div>
                        @if(isset($cash['received_at']))
                            <div>{{ __('direct_cash.receiver') }} — {{ $cash['receiver_name'] ?? $cash['received_by'] }} · {{ $cash['received_at'] }}</div>
                        @endif
                        @if(isset($cash['treasury_transaction_id']))
                            <div>{{ __('direct_cash.movement') }} #{{ $cash['treasury_transaction_id'] }}</div>
                        @endif
                        @if(isset($cash['refund']))
                            <div>{{ $cash['refund']['recipient_name'] }} · {{ $cash['refund']['refunded_at'] }} · {{ $cash['refund']['reason'] }}</div>
                            <a class="text-primary-600 underline" href="{{ route('financial-approvals.proof', ['financialApprovalRequest' => $request, 'kind' => 'refund']) }}" target="_blank" rel="noopener noreferrer">{{ __('finance.installments.approval.fields.refund_proof') }}</a>
                        @endif
                    </section>
                @endif

            @if($installmentReceipt)
                <div style="padding: 1rem 1.25rem; border-radius: 0.85rem; background: #f0fdf4; border: 1px solid #bbf7d0;" class="dark:bg-gray-900 dark:border-green-800">
                    <div style="font-weight: 800; color: #166534; margin-bottom: 0.5rem;">{{ __('finance.installments.approval.fields.receipt_and_custody') }}</div>
                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 0.65rem; font-size: 0.82rem;">
                        <div><strong>{{ __('financial.fields.receipt_number') }}:</strong> {{ $installmentReceipt->receipt_number }}</div>
                        <div><strong>{{ __('financial.approval.columns.status') }}:</strong> {{ $installmentReceipt->status?->getLabel() }}</div>
                        <div><strong>{{ __('financial.fields.collector') }}:</strong> {{ $installmentReceipt->collector?->user?->name ?? '-' }}</div>
                        @if($installmentReceipt->isCash())
                            <div><strong>{{ __('finance.installments.approval.fields.handed_over_amount') }}:</strong> {{ number_format($installmentReceipt->handedOverAmount(), 2) }}</div>
                            <div><strong>{{ __('finance.installments.approval.fields.remaining_custody') }}:</strong> {{ number_format($installmentReceipt->availableForHandover(), 2) }}</div>
                            @if(! empty($installmentReceipt->metadata['rejected_cash_settlement']['proof_path']))
                                <div>
                                    <strong>{{ __('finance.installments.approval.fields.refund_proof') }}:</strong>
                                    <a href="{{ route('financial-approvals.proof', ['financialApprovalRequest' => $request, 'kind' => 'refund']) }}" target="_blank" rel="noopener noreferrer" style="color: #1d4ed8; font-weight: 700; text-decoration: underline;">
                                        {{ __('finance.installments.approval.actions.view_proof') }}
                                    </a>
                                </div>
                            @endif
                        @else
                            <div><strong>{{ __('financial.fields.reference_number') }}:</strong> {{ $installmentReceipt->reference_number ?? '-' }}</div>
                            <div><strong>{{ __('financial.fields.destination_reference') }}:</strong> {{ $installmentReceipt->destination_reference ?? '-' }}</div>
                            @if(! empty($installmentReceipt->proof_path))
                                <div>
                                    <strong>{{ __('financial.fields.proof') }}:</strong>
                                    <a href="{{ route('financial-approvals.proof', ['financialApprovalRequest' => $request, 'kind' => 'request']) }}" target="_blank" rel="noopener noreferrer" style="color: #1d4ed8; font-weight: 700; text-decoration: underline;">
                                        {{ __('finance.installments.approval.actions.view_proof') }}
                                    </a>
                                </div>
                            @endif
                        @endif
                    </div>
                </div>
            @endif
        @endif

        @if($isViolation && $violationPayload)
            {{-- Violation Fund Request Details --}}
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 0.85rem; padding: 1.1rem 1.25rem; border-radius: 0.85rem; background: #ffffff; border: 1px solid #e2e8f0;" class="dark:bg-gray-900 dark:border-gray-700">
                <div>
                    <div style="font-size: 0.72rem; color: #64748b; margin-bottom: 0.2rem;">{{ __('violations.transactions.fields.transaction_type') }}</div>
                    <div style="font-weight: 700;">{{ $violationPayload->transactionType->getLabel() }}</div>
                </div>
                <div>
                    <div style="font-size: 0.72rem; color: #64748b; margin-bottom: 0.2rem;">{{ __('violations.transactions.fields.link_type') }}</div>
                    <div style="font-weight: 700;">{{ __('violations.transactions.fields.link_types.' . ($violationPayload->linkType === 'unlinked' && $violationPayload->transactionType->value === 'outgoing' ? 'unlinked_outgoing' : $violationPayload->linkType)) }}</div>
                </div>
                <div>
                    <div style="font-size: 0.72rem; color: #64748b; margin-bottom: 0.2rem;">{{ __('violations.transactions.fields.transaction_date') }}</div>
                    <div style="font-weight: 700; font-family: monospace;">{{ $violationPayload->transactionDate }}</div>
                </div>
                <div style="grid-column: 1 / -1;">
                    <div style="font-size: 0.72rem; color: #64748b; margin-bottom: 0.2rem;">{{ __('violations.transactions.fields.description') }}</div>
                    <div style="font-weight: 600;">{{ $violationPayload->description ?: '-' }}</div>
                </div>
            </div>

            @if($violationPayload->allocations !== [])
                <div style="overflow-x: auto; border-radius: 0.85rem; border: 1px solid #cbd5e1; background: #ffffff;" class="dark:bg-gray-900 dark:border-gray-700">
                    <table style="width: 100%; border-collapse: collapse; font-size: 0.82rem; text-align: right;">
                        <thead style="background: #1e293b; color: #f8fafc;">
                            <tr>
                                <th style="padding: 0.7rem 0.85rem;">#</th>
                                <th style="padding: 0.7rem 0.85rem;">{{ __('violations.violations.fields.violation_number') }}</th>
                                <th style="padding: 0.7rem 0.85rem; text-align: center;">{{ __('violations.violations.fields.remaining_amount') }}</th>
                                <th style="padding: 0.7rem 0.85rem; text-align: center;">{{ __('financial.approval.item_columns.requested_amount') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($violationPayload->allocations as $idx => $alloc)
                                <tr style="background: {{ $idx % 2 === 0 ? '#ffffff' : '#f8fafc' }}; border-bottom: 1px solid #e2e8f0;">
                                    <td style="padding: 0.6rem 0.85rem; font-family: monospace;">{{ $idx + 1 }}</td>
                                    <td style="padding: 0.6rem 0.85rem; font-weight: 700;">{{ $alloc['violation_number'] ?: ('#' . $alloc['violation_id']) }}</td>
                                    <td style="padding: 0.6rem 0.85rem; text-align: center; font-variant-numeric: tabular-nums;">{{ number_format($alloc['remaining_halalas'] / 100, 2) }}</td>
                                    <td style="padding: 0.6rem 0.85rem; text-align: center; font-variant-numeric: tabular-nums; font-weight: 800; color: #15803d;">{{ number_format($alloc['allocated_halalas'] / 100, 2) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            @if($violationPayload->receiptEvidence)
                <div style="padding: 1rem 1.25rem; border-radius: 0.85rem; background: #f0fdf4; border: 1px solid #bbf7d0;">
                    <div style="font-weight: 800; color: #166534; margin-bottom: 0.5rem;">{{ __('violations.transactions.approval.receipt_evidence_section') }}</div>
                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 0.65rem; font-size: 0.82rem;">
                        <div><strong>{{ __('violations.transactions.approval.collector_name') }}:</strong> {{ $violationPayload->receiptEvidence['collector_name'] ?? '-' }}</div>
                        <div><strong>{{ __('violations.transactions.approval.received_at') }}:</strong> {{ $violationPayload->receiptEvidence['received_at'] ?? '-' }}</div>
                        <div><strong>{{ __('violations.transactions.approval.reference_number') }}:</strong> {{ $violationPayload->receiptEvidence['reference_number'] ?? '-' }}</div>
                    </div>
                </div>
            @endif
        @endif

        @if($isPayroll)
            {{-- 2. Company Breakdown (Clickable Quick Filter) --}}
            @if($summaries->count() > 1)
                <div style="display: flex; flex-direction: column; gap: 0.5rem;">
                    <div style="font-weight: 800; font-size: 0.85rem; color: #334155;" class="dark:text-gray-200">{{ __('financial.approval.view_page.company_breakdown') }}</div>
                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 0.65rem;">
                        @foreach($summaries as $summary)
                            @php
                                $isSelected = (string) $summary->company_id === $companyFilter;
                            @endphp
                            <button
                                type="button"
                                wire:click="filterByCompany({{ (int) $summary->company_id }})"
                                style="text-align: right; padding: 0.75rem 0.9rem; border-radius: 0.75rem; border: 1px solid {{ $isSelected ? '#2563eb' : '#e2e8f0' }}; background: {{ $isSelected ? '#eff6ff' : '#ffffff' }}; cursor: pointer; display: flex; justify-content: space-between; align-items: center; gap: 0.5rem;"
                                class="dark:bg-gray-900 dark:border-gray-700"
                            >
                                <div>
                                    <div style="font-weight: 700; font-size: 0.82rem; color: #0f172a;" class="dark:text-white">{{ $summary->company?->trade_name ?? '-' }}</div>
                                    <div style="font-size: 0.72rem; color: #64748b;">{{ $summary->employees_count }} {{ __('financial.approval.view_page.employees_unit') }}</div>
                                </div>
                                <div style="font-weight: 800; color: #15803d; font-variant-numeric: tabular-nums;">{{ number_format((float) $summary->total_requested, 2) }}</div>
                            </button>
                        @endforeach
                    </div>
                </div>
            @endif

            {{-- 3. Search & Filter Bar --}}
            <div style="display: flex; flex-wrap: wrap; gap: 0.75rem; align-items: center; justify-content: space-between; padding: 0.85rem 1rem; border-radius: 0.75rem; background: #ffffff; border: 1px solid #e2e8f0;" class="dark:bg-gray-900 dark:border-gray-700">
                <div style="display: flex; flex-wrap: wrap; gap: 0.65rem; align-items: center; flex: 1;">
                    <input
                        type="search"
                        wire:model.live.debounce.300ms="search"
                        placeholder="{{ __('financial.approval.view_page.search_employee') }}"
                        style="min-width: 220px; flex: 1; max-width: 340px; padding: 0.45rem 0.75rem; border-radius: 0.5rem; border: 1px solid #cbd5e1; font-size: 0.82rem; background: #f8fafc;"
                        class="dark:bg-gray-800 dark:border-gray-600 dark:text-white"
                    />

                    @if($summaries->count() > 1)
                        <select
                            wire:model.live="companyFilter"
                            style="min-width: 190px; padding: 0.45rem 0.75rem; border-radius: 0.5rem; border: 1px solid #cbd5e1; font-size: 0.82rem; background: #f8fafc;"
                            class="dark:bg-gray-800 dark:border-gray-600 dark:text-white"
                        >
                            <option value="">{{ __('financial.approval.view_page.all_companies') }}</option>
                            @foreach($summaries as $summary)
                                <option value="{{ $summary->company_id }}">{{ $summary->company?->trade_name ?? '-' }}</option>
                            @endforeach
                        </select>
                    @endif
                </div>

                <div style="display: flex; align-items: center; gap: 0.5rem;">
                    <label style="font-size: 0.75rem; color: #64748b;">{{ __('financial.approval.view_page.per_page') }}:</label>
                    <select
                        wire:model.live="perPage"
                        style="padding: 0.35rem 0.65rem; border-radius: 0.5rem; border: 1px solid #cbd5e1; font-size: 0.8rem; background: #f8fafc;"
                        class="dark:bg-gray-800 dark:border-gray-600 dark:text-white"
                    >
                        <option value="25">25</option>
                        <option value="50">50</option>
                        <option value="100">100</option>
                    </select>
                </div>
            </div>

            {{-- 4. Paginated Items Table --}}
            <div style="overflow-x: auto; border-radius: 0.85rem; border: 1px solid #cbd5e1; background: #ffffff; box-shadow: 0 1px 2px rgba(0,0,0,0.04);" class="dark:bg-gray-900 dark:border-gray-700">
                <table style="width: 100%; border-collapse: collapse; font-size: 0.82rem; text-align: right;">
                    <thead style="background: #1e293b; color: #f8fafc;">
                        <tr>
                            <th style="padding: 0.7rem 0.85rem; text-align: center; width: 48px; border-bottom: 1px solid #334155;">#</th>
                            <th style="padding: 0.7rem 0.85rem; white-space: nowrap; border-bottom: 1px solid #334155;">{{ __('financial.approval.item_columns.employee') }}</th>
                            <th style="padding: 0.7rem 0.85rem; white-space: nowrap; border-bottom: 1px solid #334155;">{{ __('financial.approval.item_columns.company') }}</th>
                            <th style="padding: 0.7rem 0.85rem; text-align: center; white-space: nowrap; border-bottom: 1px solid #334155;">{{ __('financial.approval.item_columns.method') }}</th>
                            <th style="padding: 0.7rem 0.85rem; text-align: center; white-space: nowrap; border-bottom: 1px solid #334155;">{{ __('financial.approval.item_columns.net_amount') }}</th>
                            <th style="padding: 0.7rem 0.85rem; text-align: center; white-space: nowrap; border-bottom: 1px solid #334155;">{{ __('financial.approval.item_columns.previously_paid') }}</th>
                            <th style="padding: 0.7rem 0.85rem; text-align: center; white-space: nowrap; border-bottom: 1px solid #334155; color: #fde68a;">{{ __('financial.approval.item_columns.collection_deduction') }}</th>
                            <th style="padding: 0.7rem 0.85rem; text-align: center; white-space: nowrap; border-bottom: 1px solid #334155; color: #86efac;">{{ __('financial.approval.item_columns.requested_amount') }}</th>
                            <th style="padding: 0.7rem 0.85rem; white-space: nowrap; border-bottom: 1px solid #334155;">{{ __('financial.approval.item_columns.reason') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($items as $idx => $item)
                            @php
                                $rowNumber = (($items->currentPage() - 1) * $items->perPage()) + $idx + 1;
                                $itemDeduction = $deductionSummaries[(int) $item->id] ?? ['total_deduction' => 0.0, 'count' => 0, 'entries' => []];
                            @endphp
                            <tr style="background: {{ $idx % 2 === 0 ? '#ffffff' : '#f8fafc' }}; border-bottom: 1px solid #e2e8f0;">
                                <td style="padding: 0.6rem 0.85rem; text-align: center; color: #64748b; font-family: monospace;">{{ $rowNumber }}</td>
                                <td style="padding: 0.6rem 0.85rem; font-weight: 700; white-space: nowrap;">{{ $item->employee_name_snapshot }}</td>
                                <td style="padding: 0.6rem 0.85rem; color: #334155;">{{ $item->company?->trade_name ?? '-' }}</td>
                                <td style="padding: 0.6rem 0.85rem; text-align: center; white-space: nowrap;">
                                    <span style="display: inline-block; padding: 0.15rem 0.55rem; border-radius: 9999px; font-size: 0.72rem; font-weight: 600; background: #e0f2fe; color: #0369a1;">
                                        {{ $methodLabels[$item->payment_method] ?? $item->payment_method }}
                                    </span>
                                </td>
                                <td style="padding: 0.6rem 0.85rem; text-align: center; font-variant-numeric: tabular-nums;">{{ number_format((float) $item->net_amount, 2) }}</td>
                                <td style="padding: 0.6rem 0.85rem; text-align: center; font-variant-numeric: tabular-nums; color: #64748b;">{{ number_format((float) $item->previously_paid_amount, 2) }}</td>
                                <td style="padding: 0.6rem 0.85rem; text-align: center; font-variant-numeric: tabular-nums; {{ $itemDeduction['count'] > 0 ? 'background: #fffbeb;' : '' }}">
                                    @if($itemDeduction['count'] > 0)
                                        <div style="display: inline-flex; flex-direction: column; align-items: center; gap: 0.25rem;">
                                            @if(! empty($itemDeduction['has_unavailable']) && (float) $itemDeduction['total_deduction'] <= 0)
                                                <span style="font-size: 0.72rem; font-weight: 700; color: #92400e;">{{ __('financial.approval.deductions.unavailable_details') }}</span>
                                            @else
                                                <span style="font-weight: 800; color: #b45309;">{{ number_format((float) $itemDeduction['total_deduction'], 2) }}</span>
                                            @endif
                                            <button
                                                type="button"
                                                wire:click="openDeductionDetails({{ (int) $item->id }})"
                                                style="padding: 0.15rem 0.55rem; border-radius: 9999px; font-size: 0.7rem; font-weight: 700; background: #fef3c7; color: #92400e; border: 1px solid #fcd34d; cursor: pointer; white-space: nowrap;"
                                            >
                                                {{ __('financial.approval.deductions.view_details_btn') }} ({{ $itemDeduction['count'] }})
                                            </button>
                                        </div>
                                    @else
                                        <span style="color: #94a3b8;">0.00</span>
                                    @endif
                                </td>
                                <td style="padding: 0.6rem 0.85rem; text-align: center; font-variant-numeric: tabular-nums; font-weight: 800; color: #15803d; background: #f0fdf4;">{{ number_format((float) $item->requested_amount, 2) }}</td>
                                <td style="padding: 0.6rem 0.85rem; color: #475569;">{{ $item->reason_description ?? '-' }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" style="padding: 2rem; text-align: center; color: #64748b;">{{ __('financial.approval.view_page.no_items') }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                    @if($filtered['count'] > 0)
                        <tfoot>
                            <tr style="background: #f1f5f9; font-weight: 800; border-top: 2px solid #cbd5e1;">
                                <td colspan="4" style="padding: 0.7rem 0.85rem;">{{ __('financial.approval.view_page.filtered_total', ['count' => $filtered['count']]) }}</td>
                                <td style="padding: 0.7rem 0.85rem; text-align: center; font-variant-numeric: tabular-nums;">{{ number_format($filtered['net'], 2) }}</td>
                                <td style="padding: 0.7rem 0.85rem; text-align: center; font-variant-numeric: tabular-nums;">{{ number_format($filtered['prev_paid'], 2) }}</td>
                                <td style="padding: 0.7rem 0.85rem; text-align: center; font-variant-numeric: tabular-nums; color: #b45309;">{{ number_format($filtered['deductions'], 2) }}</td>
                                <td style="padding: 0.7rem 0.85rem; text-align: center; font-variant-numeric: tabular-nums; color: #15803d;">{{ number_format($filtered['requested'], 2) }}</td>
                                <td style="padding: 0.7rem 0.85rem;"></td>
                            </tr>
                        </tfoot>
                    @endif
                </table>
            </div>

            @if($items->hasPages())
                <div>
                    {{ $items->links() }}
                </div>
            @endif
        @endif

        {{-- 5. Decision & Audit Logs --}}
        <div style="display: flex; flex-direction: column; gap: 0.6rem; padding: 1rem 1.25rem; border-radius: 0.85rem; background: #ffffff; border: 1px solid #e2e8f0;" class="dark:bg-gray-900 dark:border-gray-700">
            <div style="font-weight: 800; font-size: 0.9rem; color: #1e293b;" class="dark:text-gray-200">{{ __('financial.approval.modals.logs_heading') }}</div>
            <div style="display: flex; flex-direction: column; gap: 0.45rem;">
                @foreach($request->logs as $log)
                    @php
                        $actionKey = in_array($log->action, ['cash_refunded', 'cash_transferred'], true)
                            ? 'direct_cash.'.$log->action
                            : 'financial.approval.log_actions.'.$log->action;
                        $actionLabel = __($actionKey) !== $actionKey ? __($actionKey) : $log->action;
                    @endphp
                    <div style="padding: 0.65rem 0.9rem; border-radius: 0.6rem; border: 1px solid #e2e8f0; background: #f8fafc; font-size: 0.8rem;" class="dark:bg-gray-800/60 dark:border-gray-700">
                        <div style="display: flex; justify-content: space-between; align-items: center; gap: 0.5rem; flex-wrap: wrap;">
                            <div>
                                <span style="font-weight: 700; color: #0f172a;" class="dark:text-white">{{ $actionLabel }}</span>
                                <span style="color: #64748b;"> — {{ $log->actor?->name ?? '-' }}</span>
                            </div>
                            <span style="font-size: 0.72rem; color: #64748b; font-family: monospace;">{{ $log->created_at?->format('Y-m-d H:i') }}</span>
                        </div>
                        @if($log->reason)
                            <div style="margin-top: 0.3rem; color: #475569;" class="dark:text-gray-300">{{ $log->reason }}</div>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>
    </div>

    @if($isPayroll)
        {{-- Centered Modal for Salary Deduction Details (AGENTS.md 3.7: No slide-over) --}}
        <x-filament::modal
            id="approval-deduction-details"
            width="2xl"
            icon="heroicon-o-arrows-right-left"
            icon-color="warning"
        >
            <x-slot name="heading">{{ __('financial.approval.deductions.modal_heading') }}</x-slot>

            @if($selectedDeduction)
                <div style="display: flex; flex-direction: column; gap: 1rem;">
                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 0.65rem; padding: 0.85rem 1rem; border-radius: 0.75rem; background: #f8fafc; border: 1px solid #e2e8f0;" class="dark:bg-gray-800/70 dark:border-gray-700">
                        <div>
                            <div style="font-size: 0.72rem; color: #64748b;">{{ __('financial.approval.item_columns.employee') }}</div>
                            <div style="font-weight: 800; color: #0f172a;" class="dark:text-white">{{ $selectedDeduction['employee_name'] }}</div>
                        </div>
                        <div>
                            <div style="font-size: 0.72rem; color: #64748b;">{{ __('financial.approval.item_columns.net_amount') }}</div>
                            <div style="font-weight: 700; font-variant-numeric: tabular-nums;">{{ number_format($selectedDeduction['net_amount'], 2) }} {{ $currency }}</div>
                        </div>
                        <div>
                            <div style="font-size: 0.72rem; color: #b45309;">{{ __('financial.approval.item_columns.collection_deduction') }}</div>
                            <div style="font-weight: 800; color: #b45309; font-variant-numeric: tabular-nums;">{{ number_format($selectedDeduction['total_deduction'], 2) }} {{ $currency }}</div>
                        </div>
                        <div>
                            <div style="font-size: 0.72rem; color: #15803d;">{{ __('financial.approval.item_columns.requested_amount') }}</div>
                            <div style="font-weight: 800; color: #15803d; font-variant-numeric: tabular-nums;">{{ number_format($selectedDeduction['requested_amount'], 2) }} {{ $currency }}</div>
                        </div>
                    </div>

                    @if($selectedDeduction['entries'] === [])
                        <div style="padding: 1.25rem; text-align: center; color: #64748b; font-size: 0.85rem;">
                            {{ __('financial.approval.deductions.empty') }}
                        </div>
                    @else
                        <div style="display: flex; flex-direction: column; gap: 0.75rem;">
                            @foreach($selectedDeduction['entries'] as $entry)
                                @php
                                    $statusKey = 'financial.approval.deductions.statuses.'.$entry['status'];
                                    $statusLabel = __($statusKey) !== $statusKey ? __($statusKey) : $entry['status'];
                                    $statusStyle = match ($entry['status']) {
                                        'confirmed' => 'background: #dcfce7; color: #166534; border: 1px solid #86efac;',
                                        'reserved' => 'background: #fef3c7; color: #92400e; border: 1px solid #fcd34d;',
                                        default => 'background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5;',
                                    };
                                @endphp
                                @if(! empty($entry['unavailable']))
                                    <div style="padding: 0.85rem 1rem; border-radius: 0.75rem; border: 1px solid #fde68a; background: #fffbeb; color: #92400e; font-size: 0.82rem; font-weight: 600;">
                                        {{ __('financial.approval.deductions.unavailable_details') }}
                                    </div>
                                @else
                                    <div style="border-radius: 0.75rem; border: 1px solid #e2e8f0; overflow: hidden;" class="dark:border-gray-700">
                                        <table style="width: 100%; border-collapse: collapse; font-size: 0.82rem; text-align: start;">
                                            <tbody>
                                                <tr style="border-bottom: 1px solid #f1f5f9;" class="dark:border-gray-800">
                                                    <td style="padding: 0.55rem 0.85rem; width: 42%; color: #64748b; font-weight: 600;">{{ __('financial.approval.deductions.collection_record_number') }}</td>
                                                    <td style="padding: 0.55rem 0.85rem; font-weight: 800; font-family: monospace;">{{ $entry['collection_record_number'] }}</td>
                                                </tr>
                                                <tr style="border-bottom: 1px solid #f1f5f9;" class="dark:border-gray-800">
                                                    <td style="padding: 0.55rem 0.85rem; color: #64748b; font-weight: 600;">{{ __('financial.approval.deductions.collection_month') }}</td>
                                                    <td style="padding: 0.55rem 0.85rem; font-weight: 700;">{{ $entry['collection_month'] }}</td>
                                                </tr>
                                                <tr style="border-bottom: 1px solid #f1f5f9;" class="dark:border-gray-800">
                                                    <td style="padding: 0.55rem 0.85rem; color: #64748b; font-weight: 600;">{{ __('financial.approval.deductions.collection_due_amount') }}</td>
                                                    <td style="padding: 0.55rem 0.85rem; font-variant-numeric: tabular-nums; font-weight: 700;">{{ number_format((float) $entry['collection_due_amount'], 2) }} {{ $currency }}</td>
                                                </tr>
                                                <tr style="border-bottom: 1px solid #f1f5f9;" class="dark:border-gray-800">
                                                    <td style="padding: 0.55rem 0.85rem; color: #64748b; font-weight: 600;">{{ __('financial.approval.deductions.deduction_amount') }}</td>
                                                    <td style="padding: 0.55rem 0.85rem; font-variant-numeric: tabular-nums; font-weight: 800; color: #b45309;">{{ number_format((float) $entry['deduction_amount'], 2) }} {{ $currency }}</td>
                                                </tr>
                                                <tr style="border-bottom: 1px solid #f1f5f9;" class="dark:border-gray-800">
                                                    <td style="padding: 0.55rem 0.85rem; color: #64748b; font-weight: 600;">{{ __('financial.approval.deductions.executor') }}</td>
                                                    <td style="padding: 0.55rem 0.85rem; font-weight: 600;">{{ $entry['executor_name'] }}</td>
                                                </tr>
                                                <tr style="border-bottom: 1px solid #f1f5f9;" class="dark:border-gray-800">
                                                    <td style="padding: 0.55rem 0.85rem; color: #64748b; font-weight: 600;">{{ __('financial.approval.deductions.created_at') }}</td>
                                                    <td style="padding: 0.55rem 0.85rem; font-family: monospace;">{{ $entry['created_at'] }}</td>
                                                </tr>
                                                <tr>
                                                    <td style="padding: 0.55rem 0.85rem; color: #64748b; font-weight: 600;">{{ __('financial.approval.deductions.status') }}</td>
                                                    <td style="padding: 0.55rem 0.85rem;">
                                                        <span style="display: inline-block; padding: 0.15rem 0.6rem; border-radius: 9999px; font-size: 0.74rem; font-weight: 700; {{ $statusStyle }}">
                                                            {{ $statusLabel }}
                                                        </span>
                                                    </td>
                                                </tr>
                                            </tbody>
                                        </table>
                                    </div>
                                @endif
                            @endforeach
                        </div>
                    @endif

                    <div style="display: flex; justify-content: flex-end; padding-top: 0.5rem;">
                        <x-filament::button color="gray" wire:click="closeDeductionDetails">
                            {{ __('financial.approval.deductions.close') }}
                        </x-filament::button>
                    </div>
                </div>
            @endif
        </x-filament::modal>
    @endif
</x-filament-panels::page>
