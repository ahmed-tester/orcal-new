@php
    $dir = app()->getLocale() === 'ar' ? 'rtl' : 'ltr';
    $sar = __('funds.print.sar');
    $rows = $preview['rows'] ?? [];
    $conflicts = $preview['conflicts'] ?? [];
    $warnings = $preview['warnings'] ?? [];
    $toCreate = (int) ($preview['to_create_count'] ?? 0);
    $skipped = (int) ($preview['skipped_count'] ?? 0);
    $membersCount = (int) ($preview['members_count'] ?? 0);
@endphp

<div class="rosca-pay-modal" dir="{{ $dir }}">
    @include('filament.rosca.partials.payment-modal-styles')

    @if ($preview === null)
        <div class="rosca-pay-modal__alert">
            {{ __('funds.rosca_fund_payments.generate_modal.select_fund_hint') }}
        </div>
    @else
        <div class="rosca-pay-modal__grid">
            <div class="rosca-pay-modal__stat rosca-pay-modal__stat--emerald">
                <div class="rosca-pay-modal__stat-label">{{ __('funds.rosca_fund_payments.generate_modal.to_create_count') }}</div>
                <div class="rosca-pay-modal__stat-val rosca-pay-modal__stat-val--emerald">{{ $toCreate }} / {{ $membersCount }}</div>
            </div>
            <div class="rosca-pay-modal__stat rosca-pay-modal__stat--sky">
                <div class="rosca-pay-modal__stat-label">{{ __('funds.rosca_fund_payments.generate_modal.total_scheduled_amount') }}</div>
                <div class="rosca-pay-modal__stat-val">{{ number_format((float) ($preview['total_scheduled_amount'] ?? 0), 2) }} {{ $sar }}</div>
            </div>
            <div class="rosca-pay-modal__stat rosca-pay-modal__stat--amber">
                <div class="rosca-pay-modal__stat-label">{{ __('funds.rosca_fund_payments.generate_modal.skipped_count') }}</div>
                <div class="rosca-pay-modal__stat-val rosca-pay-modal__stat-val--amber">{{ $skipped }}</div>
            </div>
            <div class="rosca-pay-modal__stat">
                <div class="rosca-pay-modal__stat-label">{{ __('funds.rosca_fund_payments.fields.period_month') }}</div>
                <div class="rosca-pay-modal__stat-val">{{ $preview['month_key'] ?? '—' }}</div>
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

        @if (! empty($warnings))
            <div class="rosca-pay-modal__alert rosca-pay-modal__alert--warn">
                <ul>
                    @foreach ($warnings as $warning)
                        <li>{{ $warning }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if ($membersCount === 0)
            <div class="rosca-pay-modal__empty">
                {{ __('funds.rosca_funds.preview.no_members') }}
            </div>
        @else
            @if (empty($conflicts) && $toCreate === 0)
                <div class="rosca-pay-modal__alert">
                    {{ __('funds.rosca_fund_payments.validation.nothing_to_generate') }}
                </div>
            @endif

            <div class="rosca-pay-modal__table-wrap">
                <table class="rosca-pay-modal__table">
                    <thead>
                        <tr>
                            <th>{{ __('funds.rosca_fund_members.fields.turn_order') }}</th>
                            <th>{{ __('funds.rosca_fund_payments.fields.member') }}</th>
                            <th>{{ __('funds.rosca_fund_payments.fields.installment_order') }}</th>
                            <th>{{ __('funds.rosca_fund_payments.fields.scheduled_amount') }}</th>
                            <th>{{ __('funds.rosca_fund_payments.generate_modal.paid_vs_obligation') }}</th>
                            <th>{{ __('funds.rosca_fund_payments.generate_modal.result_column') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr class="{{ $row['will_create'] ? '' : 'is-skipped' }}">
                                <td class="is-num">{{ $row['turn_order'] }}</td>
                                <td class="is-name">{{ $row['full_name'] }}</td>
                                <td class="is-num">{{ $row['installment_order'] ?? '—' }}</td>
                                <td class="is-num">{{ number_format((float) $row['scheduled_amount'], 2) }} {{ $sar }}</td>
                                <td class="is-num">
                                    {{ number_format((float) $row['actual_paid'], 2) }} / {{ number_format((float) $row['total_obligation'], 2) }}
                                </td>
                                <td>
                                    @if ($row['will_create'])
                                        <span class="rosca-pay-modal__badge rosca-pay-modal__badge--ok">
                                            {{ __('funds.rosca_fund_payments.generate_modal.will_create') }}
                                        </span>
                                    @else
                                        <span class="rosca-pay-modal__badge rosca-pay-modal__badge--skip">
                                            {{ $row['skip_reason'] }}
                                        </span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <div class="rosca-pay-modal__note">
            {{ __('funds.rosca_fund_payments.generate_modal.unpaid_disclaimer') }}
        </div>
    @endif
</div>
