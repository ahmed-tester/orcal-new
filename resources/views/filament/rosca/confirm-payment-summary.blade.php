@php
    $dir = app()->getLocale() === 'ar' ? 'rtl' : 'ltr';
    $sar = __('funds.print.sar');
    $projectedStatus = (string) ($preview['projected_status'] ?? 'unpaid');
    $statusModifier = match ($projectedStatus) {
        'paid' => 'rosca-pay-modal__stat-val--emerald',
        'partial' => 'rosca-pay-modal__stat-val--amber',
        default => 'rosca-pay-modal__stat-val--muted',
    };
    $pillModifier = match ($projectedStatus) {
        'paid' => 'rosca-pay-modal__pill--paid',
        'partial' => 'rosca-pay-modal__pill--partial',
        default => 'rosca-pay-modal__pill--unpaid',
    };
@endphp

<div class="rosca-pay-modal" dir="{{ $dir }}">
    @include('filament.rosca.partials.payment-modal-styles')

    <div class="rosca-pay-modal__meta">
        <div>
            <div class="rosca-pay-modal__meta-label">{{ __('funds.rosca_fund_payments.fields.member') }}</div>
            <div class="rosca-pay-modal__meta-val" title="{{ $preview['member_name'] ?? '—' }}">{{ $preview['member_name'] ?? '—' }}</div>
        </div>
        <div>
            <div class="rosca-pay-modal__meta-label">{{ __('funds.rosca_fund_payments.fields.fund') }}</div>
            <div class="rosca-pay-modal__meta-val" title="{{ $preview['fund_name'] ?? '—' }}">{{ $preview['fund_name'] ?? '—' }}</div>
        </div>
        <div>
            <div class="rosca-pay-modal__meta-label">{{ __('funds.rosca_fund_payments.fields.period_month') }}</div>
            <div class="rosca-pay-modal__meta-val">{{ $preview['period_month'] ?? '—' }}</div>
        </div>
        <div>
            <div class="rosca-pay-modal__meta-label">{{ __('funds.rosca_fund_payments.fields.installment_order') }}</div>
            <div class="rosca-pay-modal__meta-val">#{{ $preview['installment_order'] ?? 1 }}</div>
        </div>
    </div>

    <div class="rosca-pay-modal__grid">
        <div class="rosca-pay-modal__stat">
            <div class="rosca-pay-modal__stat-label">{{ __('funds.rosca_fund_payments.fields.scheduled_amount') }}</div>
            <div class="rosca-pay-modal__stat-val">{{ number_format((float) ($preview['scheduled_amount'] ?? 0), 2) }} {{ $sar }}</div>
        </div>
        <div class="rosca-pay-modal__stat rosca-pay-modal__stat--sky">
            <div class="rosca-pay-modal__stat-label">{{ __('funds.rosca_fund_payments.confirm_modal.previously_paid') }}</div>
            <div class="rosca-pay-modal__stat-val">{{ number_format((float) ($preview['current_paid_amount'] ?? 0), 2) }} {{ $sar }}</div>
        </div>
        <div class="rosca-pay-modal__stat rosca-pay-modal__stat--amber">
            <div class="rosca-pay-modal__stat-label">{{ __('funds.rosca_fund_payments.confirm_modal.remaining_on_voucher') }}</div>
            <div class="rosca-pay-modal__stat-val rosca-pay-modal__stat-val--amber">{{ number_format((float) ($preview['remaining_on_voucher'] ?? 0), 2) }} {{ $sar }}</div>
        </div>
        <div class="rosca-pay-modal__stat {{ $projectedStatus === 'paid' ? 'rosca-pay-modal__stat--emerald' : 'rosca-pay-modal__stat--amber' }}">
            <div class="rosca-pay-modal__stat-head">
                <div class="rosca-pay-modal__stat-label">{{ __('funds.rosca_fund_payments.confirm_modal.projected_paid') }}</div>
                <span class="rosca-pay-modal__pill {{ $pillModifier }}">{{ $preview['projected_status_label'] ?? '' }}</span>
            </div>
            <div class="rosca-pay-modal__stat-val {{ $statusModifier }}">{{ number_format((float) ($preview['projected_paid_amount'] ?? 0), 2) }} {{ $sar }}</div>
        </div>
    </div>

    <div class="rosca-pay-modal__strip">
        <span>{{ __('funds.rosca_fund_payments.confirm_modal.member_obligation') }}: <strong>{{ number_format((float) ($preview['member_total_obligation'] ?? 0), 2) }} {{ $sar }}</strong></span>
        <span>{{ __('funds.rosca_fund_payments.confirm_modal.member_paid') }}: <strong>{{ number_format((float) ($preview['member_actual_paid'] ?? 0), 2) }} {{ $sar }}</strong></span>
        <span>{{ __('funds.rosca_fund_payments.confirm_modal.member_remaining') }}: <strong>{{ number_format((float) ($preview['member_remaining'] ?? 0), 2) }} {{ $sar }}</strong></span>
    </div>

    @if (! empty($preview['exceeds_voucher_scheduled']))
        <div class="rosca-pay-modal__alert rosca-pay-modal__alert--warn">
            {{ __('funds.rosca_fund_payments.confirm_modal.exceeds_scheduled_warning') }}
        </div>
    @endif

    @if (! empty($preview['exceeds_member_obligation']))
        <div class="rosca-pay-modal__alert rosca-pay-modal__alert--warn">
            {{ __('funds.rosca_fund_payments.confirm_modal.exceeds_member_obligation_warning', [
                'excess' => number_format((float) ($preview['member_projected_excess'] ?? 0), 2),
            ]) }}
        </div>
    @endif
</div>
