@php
    $sar = __('funds.print.sar');
    $canPayout = (bool) ($preview['can_payout'] ?? false);
@endphp

<div class="space-y-4 text-sm" dir="rtl">
    <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <div class="rounded-lg border border-gray-200 bg-gray-50 p-3 dark:border-gray-700 dark:bg-gray-800">
            <div class="text-xs text-gray-500">{{ __('funds.rosca_fund_members.payout_modal.expected_payout') }}</div>
            <div class="mt-1 text-base font-bold text-gray-900 dark:text-white">{{ number_format((float) ($preview['expected_payout'] ?? 0), 2) }} {{ $sar }}</div>
        </div>
        <div class="rounded-lg border border-gray-200 bg-gray-50 p-3 dark:border-gray-700 dark:bg-gray-800">
            <div class="text-xs text-gray-500">{{ __('funds.rosca_fund_members.payout_modal.balance_before') }}</div>
            <div class="mt-1 text-base font-bold text-emerald-700 dark:text-emerald-400">{{ number_format((float) ($preview['balance_before'] ?? 0), 2) }} {{ $sar }}</div>
        </div>
        <div class="rounded-lg border border-gray-200 bg-gray-50 p-3 dark:border-gray-700 dark:bg-gray-800">
            <div class="text-xs text-gray-500">{{ __('funds.rosca_fund_members.payout_modal.balance_after') }}</div>
            @php $after = (float) ($preview['balance_after'] ?? 0); @endphp
            <div class="mt-1 text-base font-bold {{ $after < 0 ? 'text-red-600 dark:text-red-400' : 'text-blue-700 dark:text-blue-400' }}">
                {{ number_format($after, 2) }} {{ $sar }}
            </div>
        </div>
    </div>

    @if (! $canPayout && ! empty($preview['blocking_reason']))
        <div class="rounded-lg border border-red-300 bg-red-50 p-3 text-red-800 dark:border-red-700 dark:bg-red-950/40 dark:text-red-200">
            {{ $preview['blocking_reason'] }}
        </div>
    @else
        <div class="rounded-lg border border-blue-200 bg-blue-50 p-3 text-blue-900 dark:border-blue-800 dark:bg-blue-950/30 dark:text-blue-200">
            {{ __('funds.rosca_fund_members.payout_modal.confirm_note') }}
        </div>
    @endif
</div>
