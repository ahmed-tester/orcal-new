@php
    $dir = app()->getLocale() === 'ar' ? 'rtl' : 'ltr';
    $sar = __('funds.print.sar');
    $conflicts = $preview['conflicts'] ?? [];
    $groups = $pagination['groups'] ?? [];
    $isAllMembers = ($preview['member_scope'] ?? 'all_members') === 'all_members';
    $currentPage = (int) ($pagination['current_page'] ?? 1);
    $lastPage = (int) ($pagination['last_page'] ?? 1);
    $filteredGroups = (int) ($pagination['filtered_groups'] ?? 0);
    $totalGroups = (int) ($pagination['total_groups'] ?? 0);
    $missingDueCount = (int) ($preview['missing_due_vouchers_count'] ?? 0);
    $excludedPath = $formStatePath . '.excluded_member_ids';
    $pagePath = $formStatePath . '.preview_page';
@endphp

<div class="rosca-pay-modal rosca-bulk-modal" dir="{{ $dir }}">
    @include('filament.rosca.partials.payment-modal-styles')

    <style>
        .rosca-bulk-modal__group-row td {
            background: #eef2ff !important;
            border-top: 2px solid #cbd5e1;
            font-weight: 700;
            color: #0f172a;
        }
        .dark .rosca-bulk-modal__group-row td {
            background: #1e293b !important;
            border-top-color: #475569;
            color: #f8fafc;
        }
        .rosca-bulk-modal__group-row.is-manual-excluded td {
            background: #fffbeb !important;
        }
        .dark .rosca-bulk-modal__group-row.is-manual-excluded td {
            background: rgba(180, 83, 9, 0.2) !important;
        }
        .rosca-bulk-modal__group-head {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: .5rem;
        }
        .rosca-bulk-modal__check {
            display: inline-flex;
            align-items: center;
            gap: .4rem;
            cursor: pointer;
            font-weight: 700;
        }
        .rosca-bulk-modal__check input[type="checkbox"] {
            width: 1rem;
            height: 1rem;
            accent-color: #16a34a;
            cursor: pointer;
        }
        .rosca-bulk-modal__check.is-disabled {
            opacity: .55;
            cursor: not-allowed;
        }
        .rosca-bulk-modal__group-meta {
            display: inline-flex;
            flex-wrap: wrap;
            gap: .75rem;
            font-size: .74rem;
            font-weight: 600;
            color: #475569;
        }
        .dark .rosca-bulk-modal__group-meta {
            color: #cbd5e1;
        }
        .rosca-bulk-modal__badge--manual {
            background: #ffedd5;
            color: #9a3412;
        }
        .dark .rosca-bulk-modal__badge--manual {
            background: rgba(234, 88, 12, .25);
            color: #fdba74;
        }
        .rosca-bulk-modal__badge--missing {
            background: #e0f2fe;
            color: #075985;
        }
        .dark .rosca-bulk-modal__badge--missing {
            background: rgba(2, 132, 199, .25);
            color: #7dd3fc;
        }
        .rosca-bulk-modal__pager {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: .5rem;
            padding: .45rem .75rem;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: .6rem;
            font-size: .78rem;
        }
        .dark .rosca-bulk-modal__pager {
            background: #1e293b;
            border-color: #334155;
        }
        .rosca-bulk-modal__pager-btn {
            padding: .25rem .65rem;
            border-radius: .45rem;
            border: 1px solid #cbd5e1;
            background: #ffffff;
            color: #0f172a;
            font-weight: 700;
            cursor: pointer;
        }
        .dark .rosca-bulk-modal__pager-btn {
            background: #0f172a;
            border-color: #475569;
            color: #f8fafc;
        }
        .rosca-bulk-modal__pager-btn:disabled {
            opacity: .45;
            cursor: not-allowed;
        }
        .rosca-bulk-modal .rosca-pay-modal__table-wrap {
            max-height: 340px;
        }
    </style>

    @if ($preview === null)
        <div class="rosca-pay-modal__alert">
            {{ __('funds.rosca_fund_payments.bulk_payment.preview.select_scope_hint') }}
        </div>
    @else
        <div class="rosca-pay-modal__grid">
            <div class="rosca-pay-modal__stat rosca-pay-modal__stat--emerald">
                <div class="rosca-pay-modal__stat-label">{{ __('funds.rosca_fund_payments.bulk_payment.preview.included_members') }}</div>
                <div class="rosca-pay-modal__stat-val rosca-pay-modal__stat-val--emerald">
                    {{ (int) ($preview['included_members_count'] ?? 0) }}
                </div>
            </div>
            <div class="rosca-pay-modal__stat rosca-pay-modal__stat--sky">
                <div class="rosca-pay-modal__stat-label">{{ __('funds.rosca_fund_payments.bulk_payment.preview.included_vouchers') }}</div>
                <div class="rosca-pay-modal__stat-val">
                    {{ (int) ($preview['included_vouchers_count'] ?? 0) }}
                </div>
            </div>
            <div class="rosca-pay-modal__stat rosca-pay-modal__stat--amber">
                <div class="rosca-pay-modal__stat-label">{{ __('funds.rosca_fund_payments.bulk_payment.preview.manually_excluded') }}</div>
                <div class="rosca-pay-modal__stat-val rosca-pay-modal__stat-val--amber">
                    {{ (int) ($preview['manually_excluded_members_count'] ?? 0) }}
                </div>
            </div>
            <div class="rosca-pay-modal__stat rosca-pay-modal__stat--emerald">
                <div class="rosca-pay-modal__stat-label">{{ __('funds.rosca_fund_payments.bulk_payment.preview.total_amount') }}</div>
                <div class="rosca-pay-modal__stat-val rosca-pay-modal__stat-val--emerald">
                    {{ number_format((float) ($preview['total_amount'] ?? 0), 2) }} {{ $sar }}
                </div>
            </div>
        </div>

        @if (! empty($conflicts))
            <div class="rosca-pay-modal__alert rosca-pay-modal__alert--danger">
                <ul>
                    @foreach ($conflicts as $conflict)
                        <li>{{ $conflict }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if ($missingDueCount > 0)
            <div class="rosca-pay-modal__alert rosca-pay-modal__alert--warn">
                {{ __('funds.rosca_fund_payments.bulk_payment.preview.missing_due_notice', ['count' => $missingDueCount]) }}
            </div>
        @endif

        @if (empty($conflicts) && (int) ($preview['included_vouchers_count'] ?? 0) === 0)
            <div class="rosca-pay-modal__alert">
                {{ __('funds.rosca_fund_payments.bulk_payment.validation.no_eligible_vouchers') }}
            </div>
        @endif

        @if (empty($groups))
            <div class="rosca-pay-modal__empty">
                {{ __('funds.rosca_fund_payments.bulk_payment.preview.no_matching_rows') }}
            </div>
        @else
            <div class="rosca-pay-modal__table-wrap">
                <table class="rosca-pay-modal__table">
                    <thead>
                        <tr>
                            <th>{{ __('funds.rosca_fund_payments.bulk_payment.columns.month') }}</th>
                            <th>{{ __('funds.rosca_fund_payments.bulk_payment.columns.voucher_id') }}</th>
                            <th>{{ __('funds.rosca_fund_payments.fields.scheduled_amount') }}</th>
                            <th>{{ __('funds.rosca_fund_payments.fields.paid_amount') }}</th>
                            <th>{{ __('funds.rosca_fund_payments.bulk_payment.columns.operation_amount') }}</th>
                            <th>{{ __('funds.rosca_fund_payments.bulk_payment.columns.status_reason') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($groups as $group)
                            @php
                                $memberId = (int) $group['member_id'];
                                $hasEligible = (bool) ($group['has_eligible_vouchers'] ?? false);
                                $isIncluded = (bool) ($group['is_included'] ?? false);
                                $isManualExcluded = (bool) ($group['is_manually_excluded'] ?? false);
                            @endphp
                            <tr class="rosca-bulk-modal__group-row {{ $isManualExcluded ? 'is-manual-excluded' : '' }}">
                                <td colspan="6">
                                    <div class="rosca-bulk-modal__group-head">
                                        <div>
                                            @if ($isAllMembers)
                                                <label class="rosca-bulk-modal__check {{ $hasEligible ? '' : 'is-disabled' }}">
                                                    <input
                                                        type="checkbox"
                                                        @checked($isIncluded)
                                                        @disabled(! $hasEligible)
                                                        x-on:change="
                                                            const path = @js($excludedPath);
                                                            const id = {{ $memberId }};
                                                            const current = Array.isArray($wire.get(path)) ? $wire.get(path).map(Number) : [];
                                                            const next = $event.target.checked
                                                                ? current.filter((v) => v !== id)
                                                                : Array.from(new Set([...current, id])).sort((a, b) => a - b);
                                                            $wire.set(path, next);
                                                        "
                                                    />
                                                    <span>
                                                        {{ $group['full_name'] }}
                                                        @if ((int) ($group['turn_order'] ?? 0) > 0)
                                                            ({{ __('funds.rosca_fund_payments.bulk_payment.member_turn_badge', ['turn' => (int) $group['turn_order']]) }})
                                                        @endif
                                                    </span>
                                                </label>
                                            @else
                                                <span>
                                                    {{ $group['full_name'] }}
                                                    @if ((int) ($group['turn_order'] ?? 0) > 0)
                                                        ({{ __('funds.rosca_fund_payments.bulk_payment.member_turn_badge', ['turn' => (int) $group['turn_order']]) }})
                                                    @endif
                                                </span>
                                            @endif
                                        </div>

                                        <div class="rosca-bulk-modal__group-meta">
                                            <span>
                                                {{ __('funds.rosca_fund_payments.bulk_payment.preview.member_paid_vs_obligation') }}:
                                                {{ number_format((float) $group['actual_paid_amount'], 2) }} / {{ number_format((float) $group['obligation_amount'], 2) }} {{ $sar }}
                                            </span>
                                            <span>
                                                {{ __('funds.rosca_fund_payments.bulk_payment.preview.member_batch_total') }}:
                                                <strong>{{ number_format((float) $group['included_amount'], 2) }} {{ $sar }}</strong>
                                            </span>
                                        </div>
                                    </div>
                                </td>
                            </tr>

                            @foreach ($group['rows'] as $row)
                                @php
                                    $rowType = $row['row_type'];
                                    $badgeClass = match ($rowType) {
                                        'included' => 'rosca-pay-modal__badge--ok',
                                        'manually_excluded' => 'rosca-bulk-modal__badge--manual',
                                        'missing_voucher' => 'rosca-bulk-modal__badge--missing',
                                        default => 'rosca-pay-modal__badge--skip',
                                    };
                                @endphp
                                <tr class="{{ $rowType === 'included' ? '' : 'is-skipped' }}">
                                    <td>{{ $row['month_label'] }}</td>
                                    <td class="is-num">
                                        @if ($row['payment_id'] !== null)
                                            #{{ $row['payment_id'] }}
                                            @if ($row['installment_order'] !== null)
                                                ({{ __('funds.rosca_fund_payments.bulk_payment.installment_short', ['order' => $row['installment_order']]) }})
                                            @endif
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td class="is-num">{{ number_format((float) $row['scheduled_amount'], 2) }} {{ $sar }}</td>
                                    <td class="is-num">{{ number_format((float) $row['paid_amount'], 2) }} {{ $sar }}</td>
                                    <td class="is-num">
                                        <strong>{{ number_format((float) $row['operation_amount'], 2) }} {{ $sar }}</strong>
                                    </td>
                                    <td>
                                        <span class="rosca-pay-modal__badge {{ $badgeClass }}">
                                            @if ($rowType === 'included')
                                                {{ __('funds.rosca_fund_payments.bulk_payment.statuses.included') }}
                                            @else
                                                {{ $row['reason'] }}
                                            @endif
                                        </span>
                                    </td>
                                </tr>
                            @endforeach
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($lastPage > 1)
                <div class="rosca-bulk-modal__pager">
                    <button
                        type="button"
                        class="rosca-bulk-modal__pager-btn"
                        @disabled($currentPage <= 1)
                        x-on:click="$wire.set(@js($pagePath), {{ max(1, $currentPage - 1) }})"
                    >
                        {{ __('funds.rosca_fund_payments.bulk_payment.preview.prev_page') }}
                    </button>

                    <span>
                        {{ __('funds.rosca_fund_payments.bulk_payment.preview.page_indicator', [
                            'current' => $currentPage,
                            'last' => $lastPage,
                            'filtered' => $filteredGroups,
                            'total' => $totalGroups,
                        ]) }}
                    </span>

                    <button
                        type="button"
                        class="rosca-bulk-modal__pager-btn"
                        @disabled($currentPage >= $lastPage)
                        x-on:click="$wire.set(@js($pagePath), {{ min($lastPage, $currentPage + 1) }})"
                    >
                        {{ __('funds.rosca_fund_payments.bulk_payment.preview.next_page') }}
                    </button>
                </div>
            @endif
        @endif

        <div class="rosca-pay-modal__note">
            {{ __('funds.rosca_fund_payments.bulk_payment.preview.footer_note') }}
        </div>
    @endif
</div>
